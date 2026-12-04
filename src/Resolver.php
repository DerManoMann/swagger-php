<?php declare(strict_types=1);

/**
 * @license Apache 2.0
 */

namespace OpenApi;

use OpenApi\Contracts\KeyResolverInterface;
use OpenApi\Contracts\RefInterface;
use OpenApi\Contracts\ResolverInterface;
use OpenApi\Contracts\TypeResolverAwareInterface;
use OpenApi\Resolver\Generics;
use OpenApi\Resolver\Reflection;
use OpenApi\Spec as OA;
use OpenApi\Specification\ComponentIndex;
use OpenApi\Specification\ComponentKey;
use OpenApi\Type\SchemaType;
use OpenApi\Type\TypeResolver;
use OpenApi\Utils\AttributeFactory;
use OpenApi\Utils\TypedList;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use Psr\Log\LoggerInterface;

/**
 * Finds and resolves keys referenced by the specification that have no corresponding component.
 *
 * Two sources are inspected:
 * 1. Ref values that are raw FQCNs (not yet rewritten to `#/components/...` paths), with the
 *    qualifiers of a `Schema\Ref`
 * 2. The PHP types of a schema's documented properties that set no type of their own, and of the
 *    ones its traits add, read the way `Augmenter\Types` reads them: docblock first, in the
 *    component the property is described in. A generic class used with type arguments, such as
 *    `Envelope<Customer>`, gives the key of its copy, and a copy's own properties are read with
 *    its type arguments bound, so the classes they stand for are found too
 *
 * A `KeyResolverInterface` is asked about every key. A resolver implementing `ResolverInterface`
 * alone is asked about plain keys only: it knows the class alone, and would describe the plain
 * class for a key that means another description of it.
 */
class Resolver implements LoggerAwareInterface, TypeResolverAwareInterface
{
    use LoggerAwareTrait;

    protected const MAX_ITERATIONS = 50;

    /** how deep type arguments may nest, `Envelope<Page<Customer>>` being 2, before a use stops making copies */
    protected const MAX_TYPE_ARGUMENT_DEPTH = 3;

    protected TypeResolver $typeResolver;

    /**
     * The members whose type arguments nest too deep, reported once per run.
     *
     * @var array<string, true>
     */
    protected array $tooDeep = [];

    /**
     * The classes a reference named during the last run, resolved or not.
     *
     * @var array<string, true>
     */
    protected array $referenced = [];

    /**
     * @param TypedList<ResolverInterface>|null $resolvers defaults to the built-in resolvers
     */
    public function __construct(protected TypedList|null $resolvers = null)
    {
        $this->resolvers ??= new TypedList($this->getDefaultResolvers());
        $this->typeResolver = new TypeResolver();
    }

    public function setTypeResolver(TypeResolver $typeResolver): static
    {
        $this->typeResolver = $typeResolver;

        return $this;
    }

    /**
     * @param TypedList<ResolverInterface> $resolvers
     */
    public function setResolvers(TypedList $resolvers): static
    {
        $this->resolvers = $resolvers;

        return $this;
    }

    /**
     * Configure the resolvers via callable.
     *
     * @param callable(TypedList<ResolverInterface>): (TypedList<ResolverInterface>|void) $hook
     */
    public function withResolvers(callable $hook): static
    {
        $hook($this->resolvers);

        return $this;
    }

    /**
     * Resolve all found unresolved keys in the specification assembled so far.
     *
     * The first resolver to claim success will resolve the key. A resolver implementing
     * `LoggerAwareInterface` is given this resolver's logger first. One implementing
     * `ResolverInterface` alone is reported as deprecated, once per run.
     */
    public function resolve(Assembler $assembler): void
    {
        $this->referenced = [];
        $this->tooDeep = [];

        if ($this->resolvers->count() === 0) {
            $this->findUnresolved($assembler->getSpecification(), $assembler->getAttributeFactory());

            return;
        }

        foreach ($this->resolvers as $resolver) {
            if (!$resolver instanceof KeyResolverInterface) {
                trigger_deprecation('zircote/swagger-php', '7.2', '%s implements `ResolverInterface` alone, which is deprecated and will be removed in 8.0; implement `KeyResolverInterface`', $resolver::class);
            }

            if ($resolver instanceof LoggerAwareInterface && $this->logger instanceof LoggerInterface) {
                $resolver->setLogger($this->logger);
            }
        }

        $specification = $assembler->getSpecification();

        // keys no resolver was able to handle; not worth another attempt in this run
        $attempted = [];

        $iterations = 0;
        do {
            if (++$iterations > static::MAX_ITERATIONS) {
                throw new OpenApiException(sprintf('Resolver loop did not converge after %d iterations; check for resolvers that return true without resolving', static::MAX_ITERATIONS));
            }

            $unresolved = $this->findUnresolved($specification, $assembler->getAttributeFactory());
            $resolved = false;
            foreach ($unresolved as $id => $key) {
                if (isset($attempted[$id])) {
                    continue;
                }

                foreach ($this->resolvers as $resolver) {
                    if (!$resolver instanceof KeyResolverInterface && !$key->isPlain()) {
                        continue;
                    }

                    try {
                        $claimed = $resolver instanceof KeyResolverInterface
                            ? $resolver->resolveKey($key, $assembler)
                            : $resolver->resolve($key->class, $assembler);
                    } catch (\Throwable $throwable) {
                        // as the scan does for a class it cannot load: report it, and resolve the rest
                        $this->logger?->error("Class \"{$id}\" cannot be loaded, skipped: {$throwable->getMessage()}");
                        $attempted[$id] = true;

                        continue 2;
                    }

                    if ($claimed) {
                        $resolved = true;
                        continue 2;
                    }
                }

                $attempted[$id] = true;
            }
        } while ($resolved);
    }

    /**
     * Reports the member attributes a schema on their class would hold, where nothing made the class one.
     *
     * Run after `resolve()`, on the same assembler. A class a reference named is no stray, even
     * unresolved: the reference is reported instead. Neither is one a component's class extends or
     * implements, since `Augmenter\Inheritance` reads its members again.
     */
    public function reportUnattached(Assembler $assembler): void
    {
        $unattached = $assembler->getUnattached();
        if ($unattached === [] || !$this->logger instanceof LoggerInterface) {
            return;
        }

        $inherited = [];
        foreach (Specification\ComponentName::BUCKETS as $bucket) {
            foreach ($assembler->getSpecification()->{$bucket} as $component) {
                $class = $component->getComponentKey()?->class;
                if ($class !== null && (class_exists($class) || interface_exists($class))) {
                    $inherited += array_flip([$class, ...class_parents($class) ?: [], ...class_implements($class) ?: []]);
                }
            }
        }

        foreach ($unattached as $class => $attributes) {
            if (isset($this->referenced[$class]) || isset($inherited[$class])) {
                continue;
            }

            $short = (new \ReflectionClass($class))->getShortName();
            foreach ($attributes as $attribute) {
                $this->logger->warning('{subject} has nothing to nest into, ignored', [
                    'subject' => $attribute,
                    'hint' => "add #[OA\\Schema] to {$short} or reference it",
                    'at' => $attribute,
                ]);
            }
        }
    }

    /**
     * @return list<ResolverInterface>
     */
    protected function getDefaultResolvers(): array
    {
        return [new Generics(), new Reflection()];
    }

    /**
     * @return array<string, ComponentKey> keys that are referenced but have no component in the
     *                                     specification, by their string
     */
    protected function findUnresolved(Specification $specification, AttributeFactory $attributeFactory): array
    {
        $index = $specification->buildComponentIndex();
        $unresolved = [];

        $this->collectFromRefs($specification, $index, $unresolved);
        $this->collectFromReflectors($specification, $index, $unresolved, $attributeFactory);

        foreach ($unresolved as $key) {
            $this->referenced[$key->class] = true;
        }

        return $unresolved;
    }

    /**
     * @param array<string, ComponentKey> $unresolved
     */
    protected function collectFromRefs(Specification $specification, ComponentIndex $index, array &$unresolved): void
    {
        $specification->getWalker()->eachRef(function (RefInterface $attribute) use ($index, &$unresolved): void {
            $key = $attribute->getRefKey();
            if (!$key instanceof ComponentKey || !class_exists($key->class)) {
                return;
            }

            if (!$index->hasKey($key)) {
                $unresolved[(string) $key] = $key;
            }
        });
    }

    /**
     * The classes of the PHP types a ref will be inferred from, collected in advance.
     *
     * The resolver runs before the augmenters, so a ref inferred from a PHP type does not exist yet.
     *
     * @param array<string, ComponentKey> $unresolved
     */
    protected function collectFromReflectors(Specification $specification, ComponentIndex $index, array &$unresolved, AttributeFactory $attributeFactory): void
    {
        foreach ($specification->schemas as $schema) {
            $owner = $schema->getComponentKey();
            foreach ($this->getPropertyReflectors($schema, $attributeFactory) as $reflector) {
                $schemaType = $this->typeResolver->resolve($reflector, $owner);
                if (!$schemaType instanceof SchemaType) {
                    continue;
                }

                foreach ($this->keysOf($schemaType, $reflector) as $key) {
                    if (!$index->hasKey($key)) {
                        $unresolved[(string) $key] = $key;
                    }
                }
            }
        }
    }

    /**
     * The keys of the classes a resolved type references, in the type and the types nested in it.
     *
     * A generic class with type arguments gives the key of its copy. Nested deeper than
     * `MAX_TYPE_ARGUMENT_DEPTH`, it gives the plain class instead, which `Augmenter\Types` then
     * references: a member such as `Node<list<T>>` in `Node<T>` would otherwise ask for a deeper
     * copy on every pass.
     *
     * @return list<ComponentKey>
     */
    protected function keysOf(SchemaType $schemaType, \Reflector $reflector): array
    {
        $keys = [];
        if ($schemaType->isRef()) {
            $class = ltrim($schemaType->type, '\\');
            if (class_exists($class) || interface_exists($class) || enum_exists($class)) {
                if (!$schemaType->typeArguments || !$this->typeResolver->isGeneric($class)) {
                    $keys[] = new ComponentKey($class);
                } elseif ($this->depth($schemaType->typeArguments) <= static::MAX_TYPE_ARGUMENT_DEPTH) {
                    $keys[] = ComponentKey::generic($class, $schemaType->typeArguments);
                } else {
                    $member = $this->typeResolver->describe($reflector) . ' ' . $class;
                    if (!isset($this->tooDeep[$member])) {
                        $this->tooDeep[$member] = true;
                        $this->logger?->warning('Type arguments of "{class}" nest too deep, the plain class used', [
                            'class' => $class,
                            'at' => $reflector,
                        ]);
                    }
                    $keys[] = new ComponentKey($class);
                }
            }
        }

        $nested = [
            $schemaType->items,
            $schemaType->additionalProperties,
            ...$schemaType->oneOf ?? [],
            ...$schemaType->allOf ?? [],
            ...$schemaType->anyOf ?? [],
            ...array_values($schemaType->properties ?? []),
        ];
        foreach ($nested as $type) {
            if ($type instanceof SchemaType) {
                $keys = [...$keys, ...$this->keysOf($type, $reflector)];
            }
        }

        return $keys;
    }

    /**
     * How deep type arguments nest: `Customer` is 1, `list<Customer>` and `Page<Customer>` are 2.
     *
     * @param list<string> $typeArguments
     */
    protected function depth(array $typeArguments): int
    {
        $depth = $deepest = 1;
        foreach (str_split(implode(',', $typeArguments)) as $character) {
            if ($character === '<') {
                $deepest = max($deepest, ++$depth);
            } elseif ($character === '>') {
                --$depth;
            }
        }

        return $deepest;
    }

    /**
     * The PHP properties and promoted parameters of the schema's properties that leave their type to the PHP declaration.
     *
     * Only a property attribute on a PHP property or promoted parameter counts, and only where its
     * schema says nothing about the type yet. A public property without one is not documented, and a
     * schema built elsewhere, by a resolver from another description of the class, has no
     * reflectors on its properties.
     *
     * The properties of the class's traits count too: `Augmenter\Inheritance\Schemas` merges them
     * into the schema only after the resolver has run.
     *
     * @return list<\ReflectionProperty|\ReflectionParameter>
     */
    protected function getPropertyReflectors(OA\Schema $schema, AttributeFactory $attributeFactory): array
    {
        $reflectors = [];
        foreach ([...$schema->properties ?? [], ...$this->getTraitProperties($schema, $attributeFactory)] as $property) {
            $reflector = $property->getReflector();
            if ((!$reflector instanceof \ReflectionProperty && !$reflector instanceof \ReflectionParameter)
                || ($property->schema instanceof OA\Schema && !$this->isUntyped($property->schema))
            ) {
                continue;
            }

            $reflectors[] = $reflector;
        }

        // in the order the class declares them, which is the order their components are added in
        $declared = array_flip(array_map(
            static fn (\ReflectionProperty $property): string => $property->getName(),
            $schema->getClassReflector()?->getProperties() ?? [],
        ));
        usort($reflectors, static fn (\Reflector $left, \Reflector $right): int => ($declared[$left->getName()] ?? PHP_INT_MAX) <=> ($declared[$right->getName()] ?? PHP_INT_MAX));

        return $reflectors;
    }

    /**
     * The documented properties `Augmenter\Inheritance\Schemas` merges into the schema from the
     * class's own traits, and none for a schema it leaves alone.
     *
     * @return list<OA\Property>
     */
    protected function getTraitProperties(OA\Schema $schema, AttributeFactory $attributeFactory): array
    {
        $reflector = $schema->getClassReflector();
        if (!$reflector instanceof \ReflectionClass || $schema->getMeta(Augmenter\Inheritance\Schemas::class) === false) {
            return [];
        }

        $properties = [];
        foreach ($attributeFactory->getDirectTraits($reflector) as $trait) {
            foreach ($attributeFactory->membersOf($trait) as $member) {
                if ($member instanceof OA\Property) {
                    $properties[] = $member;
                }
            }
        }

        return $properties;
    }

    /**
     * Whether the schema leaves its type to the PHP declaration.
     *
     * Mirrors the checks `Augmenter\Types` makes before it adds a `$ref`, in `augmentProperty()`,
     * `mergeIntoSchema()` and `inferSchemaType()`; a change to one belongs in the other.
     */
    protected function isUntyped(OA\Schema $schema): bool
    {
        return $schema->ref === null
            && $schema->enum === null
            && !$schema instanceof OA\Schema\Items
            && $schema->type === null
            && $schema->oneOf === null
            && $schema->allOf === null
            && $schema->anyOf === null
            && $schema->items === null
            && !$schema->properties
            && !$schema->patternProperties;
    }
}
