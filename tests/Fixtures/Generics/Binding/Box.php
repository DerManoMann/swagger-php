<?php declare(strict_types=1);

/*
 * @license Apache 2.0
 */

namespace OpenApi\Tests\Fixtures\Generics\Binding;

/**
 * @template T
 */
class Box
{
    /** @var T */
    public mixed $data;

    /** @var list<T> */
    public array $items;
}
