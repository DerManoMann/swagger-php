<?php declare(strict_types=1);

/*
 * @license Apache 2.0
 */

namespace OpenApi\Tests\Fixtures\Generics;

use OpenApi\Spec as OA;

/**
 * A result wrapped with a count.
 *
 * @template T
 */
#[OA\Schema]
class Envelope
{
    /** @var T */
    #[OA\Property]
    public mixed $data;

    #[OA\Property]
    public int $total;
}
