<?php declare(strict_types=1);

/**
 * @license Apache 2.0
 */

namespace OpenApi\Resolver;

use OpenApi\Assembler;
use OpenApi\Contracts\KeyResolverInterface;
use OpenApi\Contracts\TypeResolverAwareInterface;
use OpenApi\Resolver\Concerns\KeyResolverTrait;
use OpenApi\Specification\ComponentKey;
use OpenApi\Type\TypeResolver;

/**
 * Makes the copy of a generic class for a set of type arguments, such as `Envelope<Customer>`.
 *
 * The copy is the class collected as its plain key would be, with attribute instances of its own,
 * and filed under the key with the type arguments. It keeps no name the class gives itself, so the
 * namer names it from the key. `Augmenter\Types` types its properties with the class's templates
 * bound to the arguments.
 *
 * A key with other qualifiers, or for a class without templates, is left to the next resolver.
 */
class Generics implements KeyResolverInterface, TypeResolverAwareInterface
{
    use KeyResolverTrait;

    public function __construct(protected TypeResolver $typeResolver = new TypeResolver())
    {
    }

    public function setTypeResolver(TypeResolver $typeResolver): static
    {
        $this->typeResolver = $typeResolver;

        return $this;
    }

    public function resolveKey(ComponentKey $key, Assembler $assembler): bool
    {
        $fqcn = $key->class;
        if (array_keys($key->qualifiers) !== [ComponentKey::TYPE_ARGUMENTS]
            || (!class_exists($fqcn) && !interface_exists($fqcn))
            || !$this->typeResolver->isGeneric($fqcn)
        ) {
            return false;
        }

        $class = new \ReflectionClass($fqcn);
        $scratch = new Assembler(attributeFactory: $assembler->getAttributeFactory());
        $scratch->collect($class);
        $scratch->addImpliedSchema($class);

        $copied = false;
        foreach ($scratch->getSpecification()->schemas as $schema) {
            if ($schema->getClassReflector()?->getName() !== $class->getName()) {
                continue;
            }

            $schema->component = null;
            $assembler->getSpecification()->add($schema->setComponentKey($key));
            $copied = true;
        }

        return $copied;
    }
}
