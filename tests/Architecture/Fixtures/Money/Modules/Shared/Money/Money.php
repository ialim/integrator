<?php

namespace ArchFixtures\Money\Modules\Shared\Money;

use BcMath\Number;

class Money
{
    public function __construct(private Number $exact) {}

    public function allowed(self $other): Number
    {
        return $this->exact->add($other->exact)->sub('1')->round(2);
    }

    public function wrong(): void
    {
        $this->exact->mul(2);
        bcdiv('1', '2');
        $twice = $this->exact * 2;
    }
}
