<?php

namespace App\Modules\Shared\Money;

use BcMath\Number;
use JsonSerializable;
use RoundingMode;

/**
 * An amount of money (AD-6): an exact decimal, never a float, in naira to 2
 * decimal places or US dollars to 4. {@see self::rounded()} is the one place
 * a figure is rounded, half-up. Amounts of one currency can be added, taken
 * away and compared; two currencies never meet.
 *
 * It does not multiply, divide or take a percentage: only Pricing does
 * (AD-7), and an architecture test holds that.
 */
final class Money implements JsonSerializable
{
    /**
     * @param  string  $amount  a plain decimal at the currency's scale: "178718.75", "55.0000"
     */
    private function __construct(public readonly string $amount, public readonly Currency $currency) {}

    /**
     * An amount as it is stored or typed: "55", "55.0000". One with more
     * decimal places than the currency holds is refused, not rounded.
     *
     * @throws InvalidMoney
     */
    public static function of(string $amount, Currency $currency): self
    {
        if (preg_match('/^-?\d+(\.\d+)?$/D', $amount) !== 1) {
            throw new InvalidMoney("\"{$amount}\" is not an amount of money.");
        }

        $money = self::rounded(new Number($amount), $currency);

        if ((new Number($money->amount))->compare($amount) !== 0) {
            throw new InvalidMoney("{$currency->value} holds at most {$currency->scale()} decimal places, so {$amount} must be rounded first.");
        }

        return $money;
    }

    public static function naira(string $amount): self
    {
        return self::of($amount, Currency::Naira);
    }

    public static function dollars(string $amount): self
    {
        return self::of($amount, Currency::Dollar);
    }

    /** A figure worked out at full precision, rounded half-up (away from zero) to what the currency holds. */
    public static function rounded(Number $exact, Currency $currency): self
    {
        $rounded = (string) $exact->round($currency->scale(), RoundingMode::HalfAwayFromZero);
        [$whole, $fraction] = array_pad(explode('.', $rounded, 2), 2, '');
        $amount = $whole.'.'.str_pad($fraction, $currency->scale(), '0');

        // "-0.00" is "0.00".
        return new self(preg_match('/[1-9]/', $amount) === 1 ? $amount : ltrim($amount, '-'), $currency);
    }

    /**
     * @throws InvalidMoney when $other is in another currency
     */
    public function plus(self $other): self
    {
        return self::rounded((new Number($this->amount))->add($this->sameCurrency($other)->amount), $this->currency);
    }

    /**
     * @throws InvalidMoney when $other is in another currency
     */
    public function minus(self $other): self
    {
        return self::rounded((new Number($this->amount))->sub($this->sameCurrency($other)->amount), $this->currency);
    }

    /**
     * Below zero when this is the smaller, 0 when they are equal, above zero when it is the larger.
     *
     * @throws InvalidMoney when $other is in another currency
     */
    public function compare(self $other): int
    {
        return (new Number($this->amount))->compare($this->sameCurrency($other)->amount);
    }

    public function equals(self $other): bool
    {
        return $this->currency === $other->currency && $this->amount === $other->amount;
    }

    /** "₦178,718.75"; "USD 55.00" and "USD 1,234.5678", at least 2 decimals; below zero "−₦38,250.00". */
    public function words(): string
    {
        [$whole, $fraction] = explode('.', ltrim($this->amount, '-'), 2);
        $grouped = (string) preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $whole);
        $minus = str_starts_with($this->amount, '-') ? "\u{2212}" : '';

        return $minus.$this->currency->sign().$grouped.'.'.str_pad(rtrim($fraction, '0'), 2, '0');
    }

    /**
     * @return array{amount: string, currency: string}
     */
    public function jsonSerialize(): array
    {
        return ['amount' => $this->amount, 'currency' => $this->currency->value];
    }

    private function sameCurrency(self $other): self
    {
        return $other->currency === $this->currency
            ? $other
            : throw new InvalidMoney("{$this->currency->value} and {$other->currency->value} are never put together.");
    }
}
