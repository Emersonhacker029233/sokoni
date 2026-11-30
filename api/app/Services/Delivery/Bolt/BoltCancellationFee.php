<?php

namespace App\Services\Delivery\Bolt;

/**
 * GET /reseller/v1/rides/cancellation_fee: what Bolt would charge Sokoni
 * for cancelling the ride now. Bolt's OpenAPI file:
 * { ride_id, amount (major units, 0 = free), currency_code }. A snapshot:
 * the fee applied may differ, so Sokoni cancels straight after asking.
 *
 * Asked just before every Sokoni cancel and kept on the delivery's admin
 * timeline only; the buyer never sees it (their timeline shows status
 * changes alone). Bolt's whole answer is kept next to the parsed amount.
 */
final class BoltCancellationFee
{
    /** @param array<string, mixed> $raw Bolt's answer, scalars only, at most 20 keys */
    public function __construct(
        public readonly ?float $amount,
        public readonly ?string $currency,
        public readonly array $raw,
    ) {}

    public static function fromArray(array $body): self
    {
        $currency = $body['currency_code'] ?? null;

        return new self(
            is_numeric($body['amount'] ?? null) ? (float) $body['amount'] : null,
            is_string($currency) && $currency !== '' ? strtoupper($currency) : null,
            self::bounded($body),
        );
    }

    /** @return array{amount: ?float, currency: ?string, bolt: array} */
    public function toArray(): array
    {
        return ['amount' => $this->amount, 'currency' => $this->currency, 'bolt' => $this->raw];
    }

    private static function bounded(array $body): array
    {
        $flat = [];
        array_walk_recursive($body, function ($value, $key) use (&$flat) {
            if (count($flat) < 20 && (is_scalar($value) || $value === null)) {
                $flat[(string) $key] = is_string($value) ? mb_substr($value, 0, 200) : $value;
            }
        });

        return $flat;
    }
}
