<?php

namespace App\Services\Delivery\Bolt;

/**
 * GET /rides/cancellation_fee: what Bolt would charge Sokoni for
 * cancelling the ride now. Asked just before every Sokoni cancel and kept
 * on the delivery's admin timeline only; the buyer never sees it (their
 * timeline shows status changes alone).
 *
 * The field names are read defensively until they are checked against
 * Bolt's OpenAPI file (docs/delivery/BOLT.md, "Still to confirm"), and
 * Bolt's whole answer is kept next to the parsed amount for the admin.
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
        $amount = null;
        $currency = null;
        foreach (['cancellation_fee', 'fee', 'amount', 'price'] as $key) {
            $value = $body[$key] ?? null;
            if (is_numeric($value)) {
                $amount = (float) $value;
                break;
            }
            if (is_array($value) && is_numeric($value['amount'] ?? $value['value'] ?? null)) {
                $amount = (float) ($value['amount'] ?? $value['value']);
                $currency = $value['currency_code'] ?? $value['currency'] ?? null;
                break;
            }
        }
        $currency ??= $body['currency_code'] ?? $body['currency'] ?? null;

        return new self($amount, is_string($currency) && $currency !== '' ? strtoupper($currency) : null, self::bounded($body));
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
