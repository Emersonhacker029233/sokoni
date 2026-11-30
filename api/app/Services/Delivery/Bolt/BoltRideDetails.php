<?php

namespace App\Services\Delivery\Bolt;

/**
 * GET /rides (ride details): the state, and the driver and tracking link
 * once Bolt has assigned someone. Bolt's documented states:
 * SEARCHING, DRIVER_ON_ROUTE_TO_CLIENT, ARRIVED_AT_CLIENT,
 * DRIVING_WITH_CLIENT, COMPLETED, NO_DRIVER_FOUND, CANCELLED,
 * CLIENT_CANCELLED, CLIENT_DID_NOT_SHOW, PAYMENT_BOOKING_FAILED.
 * Unknown fields are ignored; an unknown state is kept as it came.
 *
 * `reason` is why Bolt ended the ride when it says so, e.g. FRAUD_DETECTED
 * on a CANCELLED ride (read from `reason`, `cancellation_reason` or
 * `state_reason` until the field is checked against Bolt's OpenAPI file).
 */
final class BoltRideDetails
{
    public function __construct(
        public readonly string $rideId,
        public readonly string $state,
        public readonly ?int $etaToClientSeconds = null,
        public readonly ?string $trackingUrl = null,
        public readonly ?string $driverName = null,
        public readonly ?string $driverPhone = null,
        public readonly ?string $driverPicture = null,
        public readonly ?string $plate = null,
        public readonly ?string $model = null,
        public readonly ?string $reason = null,
    ) {}

    public static function fromArray(array $body): self
    {
        $vehicle = is_array($body['vehicle'] ?? null) ? array_change_key_case($body['vehicle'], CASE_LOWER) : [];
        $text = fn (mixed $v) => is_scalar($v) && trim((string) $v) !== '' ? trim((string) $v) : null;
        $eta = $body['eta_to_client'] ?? null;
        $reason = $text($body['reason'] ?? $body['cancellation_reason'] ?? $body['state_reason'] ?? null);

        return new self(
            (string) ($body['ride_id'] ?? ''),
            strtoupper((string) ($body['state'] ?? 'UNKNOWN')),
            is_numeric($eta) ? (int) $eta : null,
            $text($body['tracking_url'] ?? null),
            $text($vehicle['driver_name'] ?? null),
            $text($vehicle['driver_phone'] ?? null),
            $text($vehicle['driver_picture'] ?? null),
            $text($vehicle['car_reg_number'] ?? null),
            $text($vehicle['car_model'] ?? null),
            $reason === null ? null : strtoupper($reason),
        );
    }

    public function isFraud(): bool
    {
        return $this->reason === 'FRAUD_DETECTED';
    }

    /**
     * What Sokoni stores in `provider_driver` and shows the buyer and the
     * shop: name, phone, plate, model, photo, tracking link and ETA.
     * Null until Bolt has a driver.
     */
    public function driver(): ?array
    {
        if ($this->driverName === null && $this->plate === null && $this->trackingUrl === null) {
            return null;
        }

        return [
            'name' => $this->driverName,
            'phone' => $this->driverPhone,
            'plate' => $this->plate,
            'model' => $this->model,
            'photo_url' => $this->driverPicture,
            'tracking_url' => $this->trackingUrl,
            'eta_seconds' => $this->etaToClientSeconds,
        ];
    }
}
