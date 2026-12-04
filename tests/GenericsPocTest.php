<?php declare(strict_types=1);

/**
 * @license Apache 2.0
 */

namespace OpenApi\Tests;

use OpenApi\Augmenter;
use OpenApi\Builder;
use OpenApi\Builder\Mode;
use OpenApi\Loggers\CollectingLogger;
use OpenApi\Spec as OA;
use OpenApi\Specification;
use OpenApi\Specification\ComponentKey;
use OpenApi\Tests\Fixtures\Generics;
use OpenApi\Tests\Fixtures\Generics\Binding;
use OpenApi\Type\SchemaType;
use OpenApi\Type\TypeResolver;
use OpenApi\Utils\Pipeline;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * PoC: discovery finds a generic class's use, `Resolver\Generics` makes the copy, and `Types` types it
 * from the copy's key.
 */
final class GenericsPocTest extends TestCase
{
    public function testACopyIsTypedFromItsKey(): void
    {
        $logger = new CollectingLogger();

        $yaml = (new Builder())
            ->setMode(Mode::SPEC)
            ->setLogger($logger)
            // nothing references the schemas from a path; keep them to assert on
            ->withAugmenters(fn (Pipeline $augmenters): Pipeline => $augmenters->remove(Augmenter\Cleanup::class))
            ->addSource(new \ReflectionClass(Generics\CustomerResponse::class))
            ->withSpecification(fn (Specification $specification): Specification => $specification->add(new OA\Info(title: 'Generics', version: '1.0.0')))
            ->build()
            ->toYaml();

        $this->assertSame([], array_column($logger->entries(), 'message'));
        $this->assertSame(file_get_contents(__DIR__ . '/Fixtures/Generics/expected.yaml'), $yaml);
    }

    /**
     * Edge cases in one build: two copies of a class, a builtin argument, a nested one, a copy whose
     * member is generic itself, a generic class without `#[OA\Schema]`, a plain use beside the
     * copies, and arguments that grow on every level until the cap.
     *
     * Known gaps the expected document records as they are: `CustomerBox`, an `@extends Box<Customer>`
     * child, refs the plain `Box` in its `allOf`; a `T` property declared `mixed` is nullable; a
     * copy whose argument is no class gets an unreadable name.
     */
    public function testEdgeCases(): void
    {
        $logger = new CollectingLogger();

        $yaml = (new Builder())
            ->setMode(Mode::SPEC)
            ->setLogger($logger)
            ->withAugmenters(fn (Pipeline $augmenters): Pipeline => $augmenters->remove(Augmenter\Cleanup::class))
            ->addSource(new \ReflectionClass(Generics\Edge\Catalogue::class))
            ->withSpecification(fn (Specification $specification): Specification => $specification->add(new OA\Info(title: 'Edge', version: '1.0.0')))
            ->build()
            ->toYaml();

        $messages = array_column($logger->entries(), 'message');
        $this->assertCount(1, $messages);
        $this->assertStringStartsWith('Type arguments of "' . Generics\Edge\Node::class . '" nest too deep, the plain class used in ' . Generics\Edge\Node::class . '::$children', $messages[0]);
        $this->assertSame(file_get_contents(__DIR__ . '/Fixtures/Generics/Edge/expected.yaml'), $yaml);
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
