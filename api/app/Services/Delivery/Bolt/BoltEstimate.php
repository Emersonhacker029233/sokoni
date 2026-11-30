<?php

namespace App\Services\Delivery\Bolt;

/**
 * One vehicle category from POST /reseller/v2/rides/estimations, priced
 * for Sokoni's payment method.
 *
 * The fare_id is single use and expires after 5 minutes (Bolt docs), so it
 * lives only as long as the booking call that asked for it. Nothing that
 * is cached or stored (toArray) ever includes it.
 */
final class BoltEstimate
{
    public function __construct(
        public readonly ?string $fareId,
        public readonly string $category,
        public readonly ?int $etaSeconds,
        public readonly ?float $minAmount,
        public readonly ?float $maxAmount,
        public readonly ?string $currency,
    ) {}

    /**
     * A v2 category: { vehicle_category, vehicle_option: { type, ... },
     * estimations: [{ payment_method, fare_id, eta, price }] }. Null when
     * Bolt has no estimation for $paymentMethod in it. The category name
     * is `vehicle_option.type` (Bolt: it replaces `vehicle_category`).
     */
    public static function fromCategory(mixed $category, string $paymentMethod): ?self
    {
        if (! is_array($category) || ! is_array($category['estimations'] ?? null)) {
            return null;
        }

        $option = is_array($category['vehicle_option'] ?? null) ? $category['vehicle_option'] : [];
        $name = $option['type'] ?? $category['vehicle_category'] ?? null;

        foreach ($category['estimations'] as $row) {
            if (is_array($row) && strtolower((string) ($row['payment_method'] ?? '')) === $paymentMethod) {
                return self::fromArray($row, is_scalar($name) && (string) $name !== '' ? (string) $name : 'unknown');
            }
        }

        return null;
    }

    /** One estimation row: { fare_id, eta, price: { amount, minimum_amount, maximum_amount, currency_code } }. */
    public static function fromArray(array $row, string $category): self
    {
        $fareId = $row['fare_id'] ?? null;
        $price = is_array($row['price'] ?? null) ? $row['price'] : [];
        $min = self::number($price['minimum_amount'] ?? null);
        $max = self::number($price['maximum_amount'] ?? null);

        // Only the display text ("10.50–12.50€"): read the bounds from it. A
        // text it can't read unambiguously (thousands separators) leaves the
        // price unknown, so the category is not booked.
        if (($min === null || $max === null) && is_string($price['amount'] ?? null)
            && preg_match('/^[^\d,]*?([\d.]+)\s*(?:[-–]\s*[^\d,]*?([\d.]+))?[^\d,]*$/u', $price['amount'], $m) === 1) {
            $min ??= (float) $m[1];
            $max ??= isset($m[2]) && $m[2] !== '' ? (float) $m[2] : (float) $m[1];
        }

        $eta = $row['eta'] ?? null;

        return new self(
            is_scalar($fareId) && (string) $fareId !== '' ? (string) $fareId : null,
            $category,
            is_numeric($eta) ? (int) $eta : null,
            $min,
            $max,
            isset($price['currency_code']) ? strtoupper((string) $price['currency_code']) : null,
        );
    }

    /** Bolt says a null ETA means the category can't take a ride right now. */
    public function isBookable(): bool
    {
        return $this->fareId !== null && $this->etaSeconds !== null && $this->maxAmount !== null;
    }

    /** What the customer pays: the estimate's upper bound, rounded up to a whole shilling. */
    public function customerFee(): int
    {
        return (int) ceil(round((float) $this->maxAmount, 2));
    }

    /** Safe to store or cache: no fare_id. */
    public function toArray(): array
    {
        return [
            'category' => $this->category,
            'eta_seconds' => $this->etaSeconds,
            'min' => $this->minAmount,
            'max' => $this->maxAmount,
            'currency' => $this->currency,
        ];
    }

    private static function number(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }
}
