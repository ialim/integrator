<?php

namespace ArchFixtures\Money\Modules\Pricing\Actions;

class PriceUnit
{
    public function handle(string $price): float
    {
        return $price * 1.075; // Pricing may.
    }
}
