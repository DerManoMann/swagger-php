<?php declare(strict_types=1);

/*
 * @license Apache 2.0
 */

namespace OpenApi\Tests\Fixtures\Generics;

use OpenApi\Spec as OA;

// no `#[OA\Schema]` on the class: the resolver chain is only asked about a class with no
// component yet, and the PoC's resolver needs to be asked

/**
 * A result wrapped with a count.
 *
 * @template T
 */
class Envelope
{
    /** @var T */
    #[OA\Property]
    public mixed $data;

    #[OA\Property]
    public int $total;
}
