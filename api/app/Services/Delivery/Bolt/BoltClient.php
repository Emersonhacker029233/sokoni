<?php

namespace App\Services\Delivery\Bolt;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

/**
 * Bolt Ride Booker API (docs/delivery/BOLT.md), on-demand rides only.
 *
 * - Auth: OAuth2 client credentials at https://oidc.bolt.eu/token, scope
 *   ridebooker:api, form-encoded. The token is cached for 80% of Bolt's
 *   expires_in (8 of 10 minutes today) and fetched again, once, if Bolt
 *   answers 401.
 * - Retries: 429 and 5xx (and dropped connections) are retried with
 *   exponential backoff, honouring Retry-After. Creating a ride is safe to
 *   retry because its fare_id is single use: a retry of a create that did
 *   go through is refused by Bolt rather than booking twice.
 * - Every failure is logged with x-bolt-error-code, x-bolt-error-message
 *   and x-bolt-tracking, the three values Bolt support asks for.
 * - Paths (Bolt's OpenAPI file): estimation is /reseller/v2/rides/estimations,
 *   every other call /reseller/v1/rides/...
 * - Sandbox (BOLT_ENV=sandbox): the same paths under /sandbox/, each with
 *   ?uuid=BOLT_SANDBOX_UUID (Bolt's guide; Bolt has no sandbox OpenAPI
 *   file). Base URLs and some paths are config values so a change at Bolt
 *   can be followed without a code change.
 *
 * Credentials come from .env only (config/delivery.php). Nothing here is
 * ever logged with a token or secret.
 */
class BoltClient
{
    /** Bolt's CreateRideRequest limits: user.name and note_to_driver. */
    public const RIDER_NAME_MAX = 50;

    public const NOTE_TO_DRIVER_MAX = 700;

    public function __construct(private readonly array $config) {}

    public static function fromConfig(): self
    {
        return new self((array) config('delivery.bolt', []));
    }

    public function isSandbox(): bool
    {
        return ($this->config['env'] ?? 'sandbox') !== 'live';
    }

    public function isConfigured(): bool
    {
        return filled($this->config['client_id'] ?? null)
            && filled($this->config['client_secret'] ?? null)
            && (! $this->isSandbox() || filled($this->config['sandbox_uuid'] ?? null));
    }

    /**
     * POST /reseller/v2/rides/estimations (v1 is deprecated). Bolt answers
     * every category it runs in the city, each with one estimation per
     * payment method asked for. Sokoni asks for its one payment method
     * (BOLT_PAYMENT_METHOD, "business") and keeps that row per category:
     * its fare_id fixes both the price and the payment method of the ride.
     *
     * @param  list<array{lat: float, lng: float}>  $stops  pickup first, drop-off last
     * @return list<BoltEstimate>
     */
    public function estimate(array $stops): array
    {
        $paymentMethod = $this->paymentMethod();
        $body = $this->send('estimate', 'POST', 'rides/estimations', json: [
            'stops' => $this->stops($stops),
            'payment_methods' => [$paymentMethod],
        ], version: 'v2');

        // A changed answer must show up as an error to fix, never as "no driver available".
        if (! is_array($body['categories'] ?? null)) {
            throw BoltApiException::malformed('estimate', 'no categories list in the v2 answer');
        }

        return array_values(array_filter(array_map(
            fn ($category) => BoltEstimate::fromCategory($category, $paymentMethod),
            $body['categories'],
        )));
    }

    /**
     * Books the ride. $stops must be exactly the stops the fare_id was
     * estimated for, or Bolt refuses it. No payment method is sent: Bolt's
     * create request has none, the fare_id carries the one it was estimated for.
     * The rider's name and the note are cut to Bolt's limits (50 and 700).
     *
     * @param  array{name: string, phone: string}  $rider  phone: a mobile in E.164 (BoltPhone)
     * @param  list<array{lat: float, lng: float}>  $stops
     * @return string Bolt's ride_id
     */
    public function createRide(string $fareId, array $rider, array $stops, string $noteToDriver): string
    {
        $body = $this->send('create', 'POST', 'rides/create', json: [
            'fare_id' => $fareId,
            'user' => ['name' => mb_substr(trim($rider['name']), 0, self::RIDER_NAME_MAX), 'phone' => $rider['phone']],
            'stops' => $this->stops($stops),
            'note_to_driver' => mb_substr($noteToDriver, 0, self::NOTE_TO_DRIVER_MAX),
        ]);

        $rideId = $body['ride_id'] ?? null;
        if (! is_scalar($rideId) || (string) $rideId === '') {
            throw BoltApiException::malformed('create', 'no ride_id');
        }

        return (string) $rideId;
    }

    /** Bolt's fair-use rule: at most every 10 seconds per ride. */
    public function rideDetails(string $rideId): BoltRideDetails
    {
        $body = $this->send('details', 'GET', 'rides/details', query: ['ride_id' => $rideId]);

        return BoltRideDetails::fromArray(['ride_id' => $rideId, ...$body]);
    }

    /**
     * The driver's position (Bolt: "ride location", active rides only,
     * lightweight, may be called every second). One attempt and no backoff
     * sleep: the buyer's app asks again in a few seconds anyway, and a web
     * request must not hang on a rate-limited Bolt. The path is a config
     * value because Bolt's PDF doesn't give it (BOLT_LOCATION_PATH).
     */
    public function driverLocation(string $rideId): BoltDriverLocation
    {
        $body = $this->send(
            'location',
            'GET',
            (string) ($this->config['paths']['location'] ?? 'rides/location'),
            query: ['ride_id' => $rideId],
            attempts: 1,
        );

        return BoltDriverLocation::fromArray($body);
    }

    public function receipt(string $rideId): BoltReceipt
    {
        return BoltReceipt::fromArray($this->send('receipt', 'GET', 'rides/receipt', query: ['ride_id' => $rideId]));
    }

    /** What cancelling now would cost Sokoni. One attempt: a cancel never waits on it. */
    public function cancellationFee(string $rideId): BoltCancellationFee
    {
        return BoltCancellationFee::fromArray($this->send(
            'cancellation fee',
            'GET',
            (string) ($this->config['paths']['cancellation_fee'] ?? 'rides/cancellation_fee'),
            query: ['ride_id' => $rideId],
            attempts: 1,
        ));
    }

    public function cancelRide(string $rideId): void
    {
        $this->send('cancel', 'POST', (string) ($this->config['paths']['cancel'] ?? 'rides/cancel'), json: ['ride_id' => $this->rideIdValue($rideId)]);
    }

    /**
     * Sandbox only: a new isolated sandbox. With $webhooks it asks Bolt to
     * send the sandbox's ride events (`features.webhooks.enabled`, off by
     * default and only settable at creation). Returns the uuid (for
     * BOLT_SANDBOX_UUID) and whether Bolt's answer says webhooks are on.
     *
     * @return array{uuid: string, webhooks: bool}
     */
    public function sandboxCreate(bool $webhooks = false): array
    {
        $body = $this->send(
            'sandbox create',
            'POST',
            'control/create',
            json: $webhooks ? ['features' => ['webhooks' => ['enabled' => true]]] : null,
            sandboxPrefix: 'sandbox/',
            withUuid: false,
        );
        $uuid = $body['uuid'] ?? null;
        if (! is_string($uuid) || $uuid === '') {
            throw BoltApiException::malformed('sandbox create', 'no uuid');
        }

        return ['uuid' => $uuid, 'webhooks' => ($body['features']['webhooks']['enabled'] ?? false) === true];
    }

    /** Sandbox only: moves a ride to $state, as a real driver would. */
    public function sandboxSetState(string $rideId, string $state): void
    {
        $this->send('sandbox state', 'POST', 'rides/control/state', json: ['ride_id' => $this->rideIdValue($rideId), 'ride_state' => strtoupper($state)]);
    }

    public function sandboxDestroy(string $uuid): void
    {
        $this->send('sandbox destroy', 'POST', 'control/destroy', json: ['uuid' => $uuid], sandboxPrefix: 'sandbox/', withUuid: false);
    }

    /**
     * @param  'GET'|'POST'  $method
     */
    private function send(
        string $operation,
        string $method,
        string $path,
        array $query = [],
        ?array $json = null,
        ?string $sandboxPrefix = null,
        bool $withUuid = true,
        ?int $attempts = null,
        string $version = 'v1',
    ): array {
        if ($withUuid && ! $this->isConfigured()) {
            throw BoltApiException::notConfigured($operation);
        }

        $url = $this->url($path, $sandboxPrefix, $version);
        if ($this->isSandbox() && $withUuid) {
            $query['uuid'] = (string) $this->config['sandbox_uuid'];
        }

        $maxAttempts = max(1, $attempts ?? (int) ($this->config['max_attempts'] ?? 3));
        $retriedAuth = false;

        for ($attempt = 1; ; $attempt++) {
            try {
                $request = Http::withToken($this->token())
                    ->acceptJson()
                    ->connectTimeout(max(1, (int) ($this->config['connect_timeout_seconds'] ?? 5)))
                    ->timeout(max(1, (int) ($this->config['timeout_seconds'] ?? 15)));

                $response = $method === 'GET'
                    ? $request->get($url, $query)
                    : $request->post($query === [] ? $url : $url.'?'.http_build_query($query), $json ?? (object) []);
            } catch (ConnectionException $e) {
                if ($attempt < $maxAttempts) {
                    $this->backoff($attempt);

                    continue;
                }
                $exception = BoltApiException::connection($operation, $e);
                Log::warning('[bolt] '.$exception->getMessage(), $exception->context());
                throw $exception;
            }

            if ($response->successful()) {
                return (array) ($response->json() ?? []);
            }

            $exception = BoltApiException::fromResponse($operation, $response);
            Log::warning("[bolt] {$operation} failed (attempt {$attempt})", $exception->context());

            if ($response->status() === 401 && ! $retriedAuth) {
                // The cached token died early (rotated credentials): get a new one once.
                $retriedAuth = true;
                Cache::forget($this->tokenCacheKey());

                continue;
            }
            if (in_array($response->status(), BoltApiException::TRANSIENT_STATUSES, true) && $attempt < $maxAttempts && ! $exception->isAccountNotEnabled()) {
                $this->backoff($attempt, $response);

                continue;
            }

            if ($this->isSandbox() && $withUuid && ($exception->is('SANDBOX', 'UUID') || (in_array($exception->status, [404, 410], true) && ! $exception->is('MISSING_ORDER')))) {
                Log::error('[bolt] the sandbox in BOLT_SANDBOX_UUID looks expired: run `php artisan bolt:sandbox create` and put the new uuid in .env', $exception->context());
            }

            throw $exception;
        }
    }

    /**
     * Cached for 80% of Bolt's expires_in (Bolt's guide), so a request never
     * goes out with a token that dies mid-flight.
     */
    private function token(): string
    {
        $key = $this->tokenCacheKey();
        $cached = Cache::get($key);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        if (! filled($this->config['client_id'] ?? null) || ! filled($this->config['client_secret'] ?? null)) {
            throw BoltApiException::notConfigured('token');
        }

        try {
            $response = Http::asForm()
                ->acceptJson()
                ->connectTimeout(max(1, (int) ($this->config['connect_timeout_seconds'] ?? 5)))
                ->timeout(max(1, (int) ($this->config['timeout_seconds'] ?? 15)))
                ->post((string) ($this->config['token_url'] ?? 'https://oidc.bolt.eu/token'), [
                    'client_id' => $this->config['client_id'],
                    'client_secret' => $this->config['client_secret'],
                    'grant_type' => 'client_credentials',
                    'scope' => $this->config['scope'] ?? 'ridebooker:api',
                ]);
        } catch (ConnectionException $e) {
            $exception = BoltApiException::connection('token', $e);
            Log::warning('[bolt] '.$exception->getMessage(), $exception->context());
            throw $exception;
        }

        $token = $response->json('access_token');
        if ($response->failed() || ! is_string($token) || $token === '') {
            $exception = $response->failed()
                ? BoltApiException::fromResponse('token', $response)
                : BoltApiException::malformed('token', 'no access_token');
            Log::error('[bolt] could not get an access token', $exception->context());
            throw $exception;
        }

        $expiresIn = (int) ($response->json('expires_in') ?? 600);
        Cache::put($key, $token, max(1, intdiv(max(1, $expiresIn) * 4, 5)));

        return $token;
    }

    private function tokenCacheKey(): string
    {
        return 'bolt:token:'.sha1(($this->config['client_id'] ?? '').'|'.($this->config['scope'] ?? ''));
    }

    /** {base}/reseller/{v1|v2}/[sandbox/]{path}: every sandbox call carries /sandbox/ (and ?uuid=, added in send()). */
    private function url(string $path, ?string $sandboxPrefix = null, string $version = 'v1'): string
    {
        $base = rtrim((string) ($this->isSandbox()
            ? ($this->config['sandbox_base_url'] ?? 'https://node.bolt.eu/ride-booker-api-sandbox')
            : ($this->config['live_base_url'] ?? 'https://node.bolt.eu/ride-booker-api')), '/');
        $prefix = $sandboxPrefix ?? ($this->isSandbox() ? 'sandbox/' : '');
        $version = preg_match('/^v\d+$/', $version) === 1 ? $version : 'v1';

        return "{$base}/reseller/{$version}/{$prefix}".ltrim($path, '/');
    }

    /** Bolt's payment methods are business, cash and card; Sokoni's Bolt Business account pays unless set otherwise. */
    private function paymentMethod(): string
    {
        $method = strtolower(trim((string) ($this->config['payment_method'] ?? '')));

        return in_array($method, ['business', 'cash', 'card'], true) ? $method : 'business';
    }

    /** @param list<array{lat: float, lng: float}> $stops */
    private function stops(array $stops): array
    {
        return array_map(fn (array $s) => ['lat' => round((float) $s['lat'], 7), 'lng' => round((float) $s['lng'], 7)], array_values($stops));
    }

    /** Bolt's ride ids are numbers in every example. */
    private function rideIdValue(string $rideId): int|string
    {
        return ctype_digit($rideId) ? (int) $rideId : $rideId;
    }

    /** 0.4 s, 0.8 s, 1.6 s ... capped at 4 s, or Bolt's Retry-After (capped at 5 s) so a web request never hangs. */
    private function backoff(int $attempt, ?Response $response = null): void
    {
        $retryAfter = (int) ($response?->header('Retry-After') ?: 0);
        $ms = $retryAfter > 0
            ? min(5000, $retryAfter * 1000)
            : min(4000, 400 * (2 ** ($attempt - 1))) + random_int(0, 150);

        Sleep::for($ms)->milliseconds();
    }
}
