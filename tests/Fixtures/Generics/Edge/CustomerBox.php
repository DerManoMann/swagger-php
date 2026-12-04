<?php declare(strict_types=1);

/*
 * @license Apache 2.0
 */

namespace OpenApi\Tests\Fixtures\Generics\Edge;

use OpenApi\Spec as OA;

/**
 * @extends Box<Customer>
 */
#[OA\Schema]
class CustomerBox extends Box
{
}
