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
class Node
{
    /** @var T */
    #[OA\Property]
    public mixed $value;

    /** @var list<Node<list<T>>> */
    #[OA\Property]
    public array $children;
}
