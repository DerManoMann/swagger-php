<?php declare(strict_types=1);

/*
 * @license Apache 2.0
 */

namespace OpenApi\Tests\Fixtures\Generics\Edge;

use OpenApi\Spec as OA;

// no `#[OA\Schema]`: the copy is the schema its members imply

/**
 * @template T
 */
class Wrapper
{
    /** @var Page<T> */
    #[OA\Property]
    public Page $page;
}
