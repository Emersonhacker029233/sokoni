<?php

namespace App\Services\Delivery\Bolt;

use Illuminate\Http\Request;

/**
 * One call to POST /api/webhooks/bolt, read leniently: only the fields
 * Sokoni uses are picked out, anything else Bolt adds is ignored. The
 * fields may sit at the top level (Bolt's guide: ride_id, type, state) or
 * inside a `data`, `payload` or `ride` object.
 *
 * Sandbox events carry the header `X-Bolt-Environment: Sandbox` and the
 * sandbox's uuid in `event_sandbox_id`.
 */
final class BoltWebhookEvent
{
    public function __construct(
        public readonly ?string $eventId,
        public readonly ?string $eventType,
        public readonly ?string $rideId,
        public readonly ?string $rideType,
        public readonly ?string $state,
        public readonly ?string $reason,
        public readonly ?string $sandboxId,
        public readonly bool $sandboxHeader,
    ) {}

    public static function fromRequest(Request $request): self
    {
        $body = $request->json()->all();
        $find = function (string ...$keys) use ($body): ?string {
            foreach ([$body, $body['data'] ?? null, $body['payload'] ?? null, $body['ride'] ?? null] as $level) {
                if (! is_array($level)) {
                    continue;
                }
                foreach ($keys as $key) {
                    $value = $level[$key] ?? null;
                    if (is_scalar($value) && trim((string) $value) !== '') {
                        return mb_substr(trim((string) $value), 0, 100);
                    }
                }
            }

            return null;
        };
        $upper = fn (?string $v) => $v === null ? null : strtoupper($v);
        $rideId = $find('ride_id');

        return new self(
            $find('event_id'),
            $upper($find('event_type')),
            $rideId !== null && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $rideId) === 1 ? $rideId : null,
            $upper($find('type', 'ride_type')),
            $upper($find('state', 'ride_state')),
            $upper($find('reason', 'state_reason', 'cancellation_reason')),
            $find('event_sandbox_id'),
            strcasecmp(trim((string) $request->header('X-Bolt-Environment')), 'sandbox') === 0,
        );
    }

    /** Bolt marks sandbox events with a header and the sandbox uuid; either is enough to keep them off real deliveries. */
    public function isSandbox(): bool
    {
        return $this->sandboxHeader || $this->sandboxId !== null;
    }

    /** What is kept on the delivery timeline. */
    public function toArray(): array
    {
        return array_filter([
            'event_id' => $this->eventId,
            'event_type' => $this->eventType,
            'state' => $this->state,
            'reason' => $this->reason,
            'event_sandbox_id' => $this->sandboxId,
        ], fn ($v) => $v !== null);
    }
}
