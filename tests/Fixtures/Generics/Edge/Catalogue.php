<?php declare(strict_types=1);

/*
 * @license Apache 2.0
 */

namespace OpenApi\Tests\Fixtures\Generics\Edge;

use OpenApi\Spec as OA;

#[OA\Schema]
class Catalogue
{
    /** @var Box<Customer> */
    #[OA\Property]
    public Box $customer;

    /** @var Box<Order> */
    #[OA\Property]
    public Box $order;

    /** @var Box<int> */
    #[OA\Property]
    public Box $count;

    /** @var Box<Page<Customer>> */
    #[OA\Property]
    public Box $pagedCustomers;

    /** @var Wrapper<Order> */
    #[OA\Property]
    public Wrapper $orders;

    /** @var Node<Customer> */
    #[OA\Property]
    public Node $tree;

    #[OA\Property]
    public Box $raw;

    #[OA\Property]
    public CustomerBox $customerBox;
}
