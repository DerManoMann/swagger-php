<?php declare(strict_types=1);

/*
 * @license Apache 2.0
 */

namespace OpenApi\Tests\Fixtures\Generics;

use OpenApi\Assembler;
use OpenApi\Contracts\KeyResolverInterface;
use OpenApi\Resolver\Concerns\KeyResolverTrait;
use OpenApi\Specification\ComponentKey;

/**
 * Makes the copy of `Envelope` for `Envelope<Customer>`, hardcoded, when asked about `Envelope`.
 *
 * Stands in for discovery, which would find `Envelope<Customer>` in `CustomerResponse::$result`'s
 * docblock and ask about the copy's key. The copy is collected as the plain class would be, with
 * its own attribute instances, and filed under the copy's key; its name is hardcoded too.
 *
 * Asked again once the copy exists, it declines, and `Resolver\Reflection` describes the plain class.
 */
class EnvelopeResolver implements KeyResolverInterface
{
    use KeyResolverTrait;

    public function resolveKey(ComponentKey $key, Assembler $assembler): bool
    {
        $copy = ComponentKey::generic(Envelope::class, [Customer::class]);
        if (!$key->equals(new ComponentKey(Envelope::class))
            || $assembler->getSpecification()->buildComponentIndex()->hasKey($copy)
        ) {
            return false;
        }

        $class = new \ReflectionClass(Envelope::class);
        $scratch = new Assembler(attributeFactory: $assembler->getAttributeFactory());
        $scratch->collect($class);
        $scratch->addImpliedSchema($class);

        foreach ($scratch->getSpecification()->schemas as $schema) {
            $schema->component = 'CustomerEnvelope';
            $assembler->getSpecification()->add($schema->setComponentKey($copy));
        }

        return true;
    }
}
