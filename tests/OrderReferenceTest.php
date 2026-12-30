<?php

declare(strict_types=1);

namespace IvoWmg\Borica\Tests;

use InvalidArgumentException;
use IvoWmg\Borica\OrderReference;
use PHPUnit\Framework\TestCase;

class OrderReferenceTest extends TestCase
{
    public function test_an_id_becomes_six_digits_and_back_to_a_remainder(): void
    {
        foreach ([0 => '000000', 35 => '000035', 999999 => '999999', 1000000 => '000000', 2000035 => '000035'] as $id => $order) {
            $this->assertSame($order, OrderReference::fromId($id));
            $this->assertSame($id % OrderReference::MODULUS, OrderReference::toRemainder($order));
        }

        $this->expectException(InvalidArgumentException::class);
        OrderReference::fromId(-1);
    }

    public function test_only_six_digits_are_valid(): void
    {
        $this->assertTrue(OrderReference::isValid(OrderReference::allocate()));

        foreach (['', '35', '0000035', '00003a', "000035\n", ' 00035'] as $order) {
            $this->assertFalse(OrderReference::isValid($order), json_encode($order));
        }
    }
}
