<?php declare(strict_types=1);

/*
 * @license Apache 2.0
 */

namespace OpenApi\Tests\Fixtures\Generics\Edge;

use OpenApi\Spec as OA;

/**
 * @template T
 */
#[OA\Schema]
class Page
{
    /** @var list<T> */
    #[OA\Property]
    public array $items;

    #[OA\Property]
    public int $total;
}
