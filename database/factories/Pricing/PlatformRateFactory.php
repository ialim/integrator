<?php

namespace Database\Factories\Pricing;

use App\Modules\Pricing\Actions\SetPlatformRate;
use App\Modules\Pricing\Queries\PlatformRateInForce;
use Database\Factories\ActionFactory;

/**
 * Sets the Platform Rate through {@see SetPlatformRate}: pass `actor`, and
 * `rate` to change it. Test values only.
 *
 * @extends ActionFactory<PlatformRateInForce>
 */
final class PlatformRateFactory extends ActionFactory
{
    protected function action(): string
    {
        return SetPlatformRate::class;
    }

    protected function definition(): array
    {
        return [
            'rate' => '1,350.00',
            'source' => "Our bank's dollar rate at 8:40 am",
            'spread' => '6.00',
            'reason' => 'The bank moved',
            'firstRateConfirmed' => true,
        ];
    }
}
