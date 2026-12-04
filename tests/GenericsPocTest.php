<?php declare(strict_types=1);

/**
 * @license Apache 2.0
 */

namespace OpenApi\Tests;

use OpenApi\Augmenter;
use OpenApi\Builder;
use OpenApi\Builder\Mode;
use OpenApi\Loggers\CollectingLogger;
use OpenApi\Resolver;
use OpenApi\Spec as OA;
use OpenApi\Specification;
use OpenApi\Specification\ComponentKey;
use OpenApi\Tests\Fixtures\Generics;
use OpenApi\Tests\Fixtures\Generics\Binding;
use OpenApi\Type\SchemaType;
use OpenApi\Type\TypeResolver;
use OpenApi\Utils\Pipeline;
use OpenApi\Utils\TypedList;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * PoC: a resolver makes the copy of a generic class, and `Types` types it from the copy's key.
 */
final class GenericsPocTest extends TestCase
{
    public function testACopyIsTypedFromItsKey(): void
    {
        $logger = new CollectingLogger();

        $yaml = (new Builder())
            ->setMode(Mode::SPEC)
            ->setLogger($logger)
            ->withResolver(fn (Resolver $resolver): Resolver => $resolver->withResolvers(
                fn (TypedList $resolvers): TypedList => $resolvers->insert(new Generics\EnvelopeResolver(), Resolver\Reflection::class),
            ))
            // nothing references the schemas from a path; keep them to assert on
            ->withAugmenters(fn (Pipeline $augmenters): Pipeline => $augmenters->remove(Augmenter\Cleanup::class))
            ->addSource(new \ReflectionClass(Generics\CustomerResponse::class))
            // discovery would find it in the copy's key; the hardcoded resolver does not
            ->addSource(new \ReflectionClass(Generics\Customer::class))
            ->withSpecification(fn (Specification $specification): Specification => $specification->add(new OA\Info(title: 'Generics', version: '1.0.0')))
            ->build()
            ->toYaml();

        $this->assertSame([], array_column($logger->entries(), 'message'));
        $this->assertSame(file_get_contents(__DIR__ . '/Fixtures/Generics/expected.yaml'), $yaml);
    }

    /**
     * @return iterable<string, array{string, ?ComponentKey, string}>
     */
    public static function bindings(): iterable
    {
        $copy = static fn (string $typeArgument): ComponentKey => ComponentKey::generic(Binding\Box::class, [$typeArgument]);

        yield 'no owner' => ['data', null, '{}'];
        yield 'a copy' => ['data', $copy(Binding\Item::class), Binding\Item::class];
        yield 'a copy, list<T>' => ['items', $copy(Binding\Item::class), 'array<' . Binding\Item::class . '>'];
        yield 'a copy with a nested argument' => ['data', $copy('list<' . Binding\Item::class . '>'), 'array<' . Binding\Item::class . '>'];
        yield 'a child through @extends' => ['data', new ComponentKey(Binding\ItemBox::class), Binding\Item::class];
        yield 'a child through @extends, list<T>' => ['items', new ComponentKey(Binding\ItemBox::class), 'array<' . Binding\Item::class . '>'];
        yield 'a generic child\'s copy, @extends Box<list<U>>' => ['data', ComponentKey::generic(Binding\PagedBox::class, [Binding\Item::class]), 'array<' . Binding\Item::class . '>'];
    }

    /**
     * The `TypeResolver` binds the templates of a member's class from the component it is described in.
     */
    #[DataProvider('bindings')]
    public function testTheOwnerBindsTheTemplates(string $property, ?ComponentKey $owner, string $expected): void
    {
        $resolved = (new TypeResolver())->resolve(new \ReflectionProperty(Binding\Box::class, $property), $owner);

        $this->assertSame($expected, $this->describe($resolved));
    }

    public function testAChildOfAClassWithoutTemplatesResolvesAsBefore(): void
    {
        $typeResolver = new TypeResolver();
        $reflector = new \ReflectionProperty(Binding\Plain::class, 'item');

        $this->assertSame(Binding\Item::class, $this->describe($typeResolver->resolve($reflector, new ComponentKey(Binding\PlainChild::class))));
        $this->assertSame(Binding\Item::class, $this->describe($typeResolver->resolve($reflector)));
    }

    protected function describe(?SchemaType $schemaType): string
    {
        return match (true) {
            !$schemaType instanceof SchemaType => 'null',
            $schemaType->items instanceof SchemaType => 'array<' . $this->describe($schemaType->items) . '>',
            $schemaType->type === null => '{}',
            is_string($schemaType->type) => $schemaType->type,
            default => json_encode($schemaType->type, JSON_THROW_ON_ERROR),
        };
    }
}
