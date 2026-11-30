<?php

namespace App\Services\Delivery\Bolt;

use Illuminate\Support\Carbon;

/**
 * GET /reseller/v1/rides/location: where the Bolt driver is right now.
 * Bolt's OpenAPI file: { ride_id, location: { lat, lng }, bearing }, the
 * bearing between -360 and 360 and optional. Active rides only.
 *
 * Bolt sends no time with the point: it is the driver's live position, so
 * it is stamped with the moment Sokoni fetched it. That stamp is what the
 * buyer's map shows as "last seen" once the position goes stale.
 *
 * A body without a usable coordinate is a malformed answer, never a pin
 * at 0,0.
 */
final class BoltDriverLocation
{
    public function __construct(
        public readonly float $lat,
        public readonly float $lng,
        public readonly ?Carbon $recordedAt = null,
        public readonly ?float $bearing = null,
    ) {}

    public static function fromArray(array $body): self
    {
        $point = is_array($body['location'] ?? null) ? $body['location'] : [];
        $lat = self::number($point['lat'] ?? null);
        $lng = self::number($point['lng'] ?? null);
        if ($lat === null || $lng === null || abs($lat) > 90 || abs($lng) > 180 || ($lat == 0.0 && $lng == 0.0)) {
            throw BoltApiException::malformed('location', 'no driver coordinates');
        }

        return new self($lat, $lng, now(), self::number($body['bearing'] ?? null));
    }

    /** What the app and the cache get: no Bolt-specific shape leaks out. */
    public function toArray(): array
    {
        return [
            'lat' => round($this->lat, 6),
            'lng' => round($this->lng, 6),
            'bearing' => $this->bearing === null ? null : round(fmod(fmod($this->bearing, 360) + 360, 360), 1),
            'recorded_at' => $this->recordedAt?->toIso8601String(),
        ];
    }

    private static function number(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }
}
