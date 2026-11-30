<?php

namespace App\Services\Delivery\Bolt;

use Illuminate\Http\Request;

/**
 * One call to POST /api/webhooks/bolt. Bolt's guide, ride.state_changed.v1:
 *
 *   { event_id, event_type, event_created_at, ride_id, type, state,
 *     event_occurred_at, reason? }
 *
 * all at the top level. Only the fields Sokoni uses are picked out;
 * anything Bolt adds later is ignored, and unknown values are kept as
 * they came. Sandbox events also carry the header
 * `X-Bolt-Environment: Sandbox` and the sandbox's uuid in
 * `event_sandbox_id`; production events never have either.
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
        $field = function (string $key) use ($body): ?string {
            $value = $body[$key] ?? null;

            return is_scalar($value) && trim((string) $value) !== '' ? mb_substr(trim((string) $value), 0, 100) : null;
        };
        $upper = fn (?string $v) => $v === null ? null : strtoupper($v);
        $rideId = $field('ride_id');

        return new self(
            $field('event_id'),
            $field('event_type'),
            $rideId !== null && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $rideId) === 1 ? $rideId : null,
            $upper($field('type')),
            $upper($field('state')),
            $upper($field('reason')),
            $field('event_sandbox_id'),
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
