<?php

namespace Tests\Feature\Delivery\Bolt;

use App\Services\Delivery\Bolt\BoltApiException;
use App\Services\Delivery\Bolt\BoltClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/** The Ride Booker HTTP layer on its own: auth, URLs, parsing, retries and error headers. */
class BoltClientTest extends TestCase
{
    use FakesBolt;

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
    }

    public function test_token_is_fetched_form_encoded_with_client_credentials_and_cached_for_80_percent_of_its_life(): void
    {
        Http::fake([
            self::TOKEN_URL => Http::response(['access_token' => 'tok-1', 'expires_in' => 600, 'token_type' => 'Bearer']),
            '*/rides/estimations*' => Http::response(['categories' => [], 'stops' => []]),
        ]);
        $client = $this->boltClient();

        $client->estimate($this->stops());
        $client->estimate($this->stops());

        Http::assertSentCount(3); // one token + two estimates
        Http::assertSent(fn (Request $r) => $r->url() === self::TOKEN_URL
            && $r->isForm()
            && $r['grant_type'] === 'client_credentials'
            && $r['scope'] === 'ridebooker:api'
            && $r['client_id'] === 'test-client'
            && $r['client_secret'] === 'test-secret');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'estimations') && $r->hasHeader('Authorization', 'Bearer tok-1'));

        // Still cached just before 80% of 600 s ...
        $this->travel(479)->seconds();
        $client->estimate($this->stops());
        Http::assertSentCount(4);

        // ... and replaced from 480 s on.
        $this->travel(2)->seconds();
        $client->estimate($this->stops());
        Http::assertSentCount(6);
    }

    public function test_a_longer_token_lifetime_is_cached_for_80_percent_of_it_not_a_fixed_margin(): void
    {
        Http::fake([
            self::TOKEN_URL => Http::response(['access_token' => 'tok-1', 'expires_in' => 3600, 'token_type' => 'Bearer']),
            '*/rides/estimations*' => Http::response(['categories' => [], 'stops' => []]),
        ]);
        $client = $this->boltClient();

        $client->estimate($this->stops());
        $this->travel(2879)->seconds();
        $client->estimate($this->stops());
        Http::assertSentCount(3); // still the first token at 2879 s

        $this->travel(2)->seconds();
        $client->estimate($this->stops());
        Http::assertSentCount(5); // 2881 s > 80% of 3600 s: a new token
    }

    public function test_estimation_is_on_v2_every_other_call_on_v1_and_sandbox_calls_carry_sandbox_and_uuid(): void
    {
        Http::fake(function (Request $r) {
            if ($r->url() === self::TOKEN_URL) {
                return $this->tokenResponse();
            }

            return Http::response(match (true) {
                str_contains($r->url(), '/estimations') => ['categories' => [], 'stops' => []],
                str_contains($r->url(), '/receipt') => ['ride_id' => 1001, 'amount' => 1],
                str_contains($r->url(), '/cancellation_fee') => ['ride_id' => 1001, 'amount' => 0, 'currency_code' => 'TZS'],
                str_contains($r->url(), '/rides/create') => ['ride_id' => 1001],
                default => ['ride_id' => 1001, 'state' => 'SEARCHING', 'location' => ['lat' => -6.8, 'lng' => 39.2]],
            });
        });

        foreach (['sandbox' => [], 'live' => ['env' => 'live', 'sandbox_uuid' => null]] as $env => $config) {
            $client = $this->boltClient($config);
            $client->estimate($this->stops());
            $client->createRide('F', ['name' => 'Duka', 'phone' => '+255754000111'], $this->stops(), 'note');
            $client->rideDetails('1001');
            $client->driverLocation('1001');
            $client->cancellationFee('1001');
            $client->cancelRide('1001');
            $client->receipt('1001');
        }

        $urls = Http::recorded()->map(fn ($pair) => $pair[0]->url())->reject(fn ($u) => $u === self::TOKEN_URL)->values()->all();
        $sandbox = 'https://node.bolt.eu/ride-booker-api-sandbox/reseller';
        $live = 'https://node.bolt.eu/ride-booker-api/reseller';
        $this->assertSame([
            "{$sandbox}/v2/sandbox/rides/estimations?uuid=sandbox-uuid-1",
            "{$sandbox}/v1/sandbox/rides/create?uuid=sandbox-uuid-1",
            "{$sandbox}/v1/sandbox/rides/details?ride_id=1001&uuid=sandbox-uuid-1",
            "{$sandbox}/v1/sandbox/rides/location?ride_id=1001&uuid=sandbox-uuid-1",
            "{$sandbox}/v1/sandbox/rides/cancellation_fee?ride_id=1001&uuid=sandbox-uuid-1",
            "{$sandbox}/v1/sandbox/rides/cancel?uuid=sandbox-uuid-1",
            "{$sandbox}/v1/sandbox/rides/receipt?ride_id=1001&uuid=sandbox-uuid-1",
            "{$live}/v2/rides/estimations",
            "{$live}/v1/rides/create",
            "{$live}/v1/rides/details?ride_id=1001",
            "{$live}/v1/rides/location?ride_id=1001",
            "{$live}/v1/rides/cancellation_fee?ride_id=1001",
            "{$live}/v1/rides/cancel",
            "{$live}/v1/rides/receipt?ride_id=1001",
        ], $urls);
    }

    public function test_estimation_asks_for_the_business_payment_method_with_the_stops(): void
    {
        Http::fake([self::TOKEN_URL => $this->tokenResponse(), '*' => Http::response(['categories' => [], 'stops' => []])]);

        $this->boltClient()->estimate($this->stops());
        $this->boltClient(['payment_method' => 'nonsense'])->estimate($this->stops());

        Http::assertSentCount(3);
        $estimates = Http::recorded(fn (Request $r) => str_contains($r->url(), '/estimations'));
        $this->assertCount(2, $estimates);
        foreach ($estimates as [$request]) {
            $this->assertSame(['stops' => $this->stops(), 'payment_methods' => ['business']], $request->data());
        }
    }

    public function test_an_estimation_answer_without_a_categories_list_is_an_error_not_no_driver(): void
    {
        // The deprecated v1 shape.
        Http::fake([self::TOKEN_URL => $this->tokenResponse(), '*' => Http::response(['estimations' => []])]);

        $this->expectException(BoltApiException::class);
        $this->expectExceptionMessage('no categories list in the v2 answer');
        $this->boltClient()->estimate($this->stops());
    }

    public function test_v2_estimates_keep_each_categorys_row_for_the_payment_method(): void
    {
        Http::fake([
            self::TOKEN_URL => $this->tokenResponse(),
            self::SANDBOX_V2.'/rides/estimations*' => Http::response([
                'categories' => [
                    [
                        // Bolt's own example: only the display text for the price.
                        'vehicle_category' => 'comfort',
                        'vehicle_option' => ['type' => 'comfort', 'seats' => 4, 'name' => 'Comfort', 'description' => 'Newer cars', 'category_image_url' => 'https://img'],
                        'seats' => 4,
                        'estimations' => [
                            ['payment_method' => 'cash', 'fare_id' => 'F-CASH', 'eta' => 100, 'price' => ['amount' => '9.00-10.00', 'currency_code' => 'EUR']],
                            ['payment_method' => 'business', 'fare_id' => 'F-1', 'eta' => 200, 'price' => ['amount' => '10.50–12.50€', 'currency_code' => 'eur']],
                        ],
                    ],
                    [
                        // vehicle_option.type replaces the vehicle_category enum.
                        'vehicle_category' => 'other',
                        'vehicle_option' => ['type' => 'bolt', 'name' => 'Bolt', 'description' => 'Affordable rides', 'category_image_url' => 'https://img'],
                        'seats' => 4,
                        'estimations' => [['payment_method' => 'business', 'fare_id' => 'F-2', 'eta' => null, 'price' => ['amount' => 'TSh 4,000–5,000', 'minimum_amount' => 4000, 'maximum_amount' => 5000, 'currency_code' => 'TZS']]],
                    ],
                    // No business row: not bookable for Sokoni.
                    ['vehicle_category' => 'xl', 'vehicle_option' => ['type' => 'xl'], 'seats' => 6, 'estimations' => [['payment_method' => 'card', 'fare_id' => 'F-3', 'eta' => 60, 'price' => ['amount' => '20', 'currency_code' => 'EUR']]]],
                    // A display text with thousands separators is not guessed at.
                    ['vehicle_category' => 'van', 'vehicle_option' => ['type' => 'van'], 'seats' => 8, 'estimations' => [['payment_method' => 'business', 'fare_id' => 'F-4', 'eta' => 60, 'price' => ['amount' => 'TSh 9,000–11,000', 'currency_code' => 'TZS']]]],
                ],
                'stops' => $this->stops(),
            ]),
        ]);

        [$comfort, $bolt, $van] = $this->boltClient()->estimate($this->stops());

        $this->assertSame(['comfort', 'F-1', 10.5, 12.5, 'EUR'], [$comfort->category, $comfort->fareId, $comfort->minAmount, $comfort->maxAmount, $comfort->currency]);
        $this->assertTrue($comfort->isBookable());
        $this->assertSame(13, $comfort->customerFee());
        $this->assertSame(['bolt', 4000.0, 5000.0], [$bolt->category, $bolt->minAmount, $bolt->maxAmount]);
        $this->assertFalse($bolt->isBookable(), 'a null ETA means the category cannot take a ride now');
        $this->assertSame('van', $van->category);
        $this->assertNull($van->maxAmount);
        $this->assertFalse($van->isBookable());
        $this->assertArrayNotHasKey('fare_id', $comfort->toArray());
    }

    public function test_create_sends_fare_rider_stops_and_note_and_no_payment_method(): void
    {
        Http::fake([
            self::TOKEN_URL => $this->tokenResponse(),
            self::SANDBOX.'/rides/create?uuid=*' => Http::response(['ride_id' => 1001]),
        ]);

        $rideId = $this->boltClient()->createRide('FARE-X', ['name' => 'Duka la Juma', 'phone' => '+255754000111'], $this->stops(), 'Order SK1');

        $this->assertSame('1001', $rideId);
        // Bolt's CreateRideRequest: fare_id, user, stops, note_to_driver. The fare_id carries the payment method.
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_contains($r->url(), '/rides/create?')
            && $r->data() === [
                'fare_id' => 'FARE-X',
                'user' => ['name' => 'Duka la Juma', 'phone' => '+255754000111'],
                'stops' => $this->stops(),
                'note_to_driver' => 'Order SK1',
            ]);
    }

    public function test_create_keeps_the_rider_name_and_note_within_bolts_limits(): void
    {
        Http::fake([self::TOKEN_URL => $this->tokenResponse(), self::SANDBOX.'/rides/create?uuid=*' => Http::response(['ride_id' => 1001])]);

        $this->boltClient()->createRide('FARE-X', ['name' => '  '.str_repeat('Duka ', 20), 'phone' => '+255754000111'], $this->stops(), str_repeat('n', 800));

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/rides/create?')
            && mb_strlen($r['user']['name']) === 50 && str_starts_with($r['user']['name'], 'Duka Duka')
            && mb_strlen($r['note_to_driver']) === 700);
    }

    public function test_ride_details_read_the_driver_and_tracking_link(): void
    {
        Http::fake([
            self::TOKEN_URL => $this->tokenResponse(),
            self::SANDBOX.'/rides/details?*' => Http::response($this->detailsBody('1001', 'DRIVER_ON_ROUTE_TO_CLIENT')),
        ]);

        $details = $this->boltClient()->rideDetails('1001');

        $this->assertSame('DRIVER_ON_ROUTE_TO_CLIENT', $details->state);
        $this->assertSame([
            'name' => 'Seyf Driver', 'phone' => '+255700667788', 'plate' => 'T123ABC', 'model' => 'Toyota IST',
            'photo_url' => 'https://driver-picture-url/', 'tracking_url' => 'https://bolt.eu/track/abc', 'eta_seconds' => 180,
        ], $details->driver());
        Http::assertSent(fn (Request $r) => $r->method() === 'GET' && str_contains($r->url(), 'ride_id=1001') && str_contains($r->url(), 'uuid=sandbox-uuid-1'));
    }

    public function test_429_and_500_are_retried_with_backoff_then_succeed(): void
    {
        Http::fake([
            self::TOKEN_URL => $this->tokenResponse(),
            self::SANDBOX_V2.'/rides/estimations*' => Http::sequence()
                ->push('', 429, ['Retry-After' => '1', 'x-bolt-error-code' => 'RATE'])
                ->push('', 500, ['x-bolt-error-code' => 'INTERNAL'])
                ->push(['categories' => [], 'stops' => []]),
        ]);

        $this->assertSame([], $this->boltClient()->estimate($this->stops()));

        Sleep::assertSleptTimes(2);
        // Bolt's Retry-After (1 s) first, then exponential backoff with jitter (800-950 ms).
        Sleep::assertSlept(fn ($duration) => (int) $duration->totalMilliseconds === 1000);
        Sleep::assertSlept(fn ($duration) => $duration->totalMilliseconds >= 800 && $duration->totalMilliseconds <= 950);
    }

    public function test_a_persistent_500_throws_with_the_bolt_headers_and_logs_them(): void
    {
        Log::spy();
        Http::fake([
            self::TOKEN_URL => $this->tokenResponse(),
            self::SANDBOX_V2.'/rides/estimations*' => Http::response('', 500, [
                'x-bolt-error-code' => 'RIDE_BOOKER_API_INTERNAL',
                'x-bolt-error-message' => 'Boom',
                'x-bolt-tracking' => 'trk-123',
            ]),
        ]);

        try {
            $this->boltClient()->estimate($this->stops());
            $this->fail('expected a BoltApiException');
        } catch (BoltApiException $e) {
            $this->assertSame(500, $e->status);
            $this->assertSame('RIDE_BOOKER_API_INTERNAL', $e->errorCode);
            $this->assertSame('Boom', $e->errorMessage);
            $this->assertSame('trk-123', $e->tracking);
            $this->assertTrue($e->isTransient());
        }

        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context) => str_contains($message, '[bolt] estimate failed')
            && $context['x-bolt-error-code'] === 'RIDE_BOOKER_API_INTERNAL'
            && $context['x-bolt-error-message'] === 'Boom'
            && $context['x-bolt-tracking'] === 'trk-123')->times(3);
    }

    public function test_a_400_is_not_retried_and_carries_validation_errors(): void
    {
        Http::fake([
            self::TOKEN_URL => $this->tokenResponse(),
            self::SANDBOX.'/rides/create?uuid=*' => Http::response(
                ['validation_errors' => [['error' => 'Validation error', 'property' => 'user', 'children' => [['error' => 'Not string', 'property' => 'phone']]]]],
                400,
                ['x-bolt-error-code' => 'RIDE_BOOKER_API_INVALID_FARE_ID'],
            ),
        ]);

        try {
            $this->boltClient()->createRide('OLD', ['name' => 'Shop', 'phone' => '+255754000111'], $this->stops(), 'n');
            $this->fail('expected a BoltApiException');
        } catch (BoltApiException $e) {
            $this->assertTrue($e->isFareRejected());
            $this->assertFalse($e->isTransient());
            $this->assertSame('user', $e->validationErrors[0]['property']);
        }
        Sleep::assertNeverSlept();
    }

    public function test_the_error_name_is_read_from_the_body_when_the_headers_lack_it(): void
    {
        // Bolt's guide: every error body has at least {code, message}.
        Http::fake([
            self::TOKEN_URL => $this->tokenResponse(),
            self::SANDBOX_V2.'/rides/estimations*' => Http::response(['code' => 12345, 'message' => 'RIDE_BOOKER_API_NO_MATCHING_CITY'], 422),
        ]);

        try {
            $this->boltClient()->estimate($this->stops());
            $this->fail('expected a BoltApiException');
        } catch (BoltApiException $e) {
            $this->assertSame('12345', $e->errorCode);
            $this->assertSame('RIDE_BOOKER_API_NO_MATCHING_CITY', $e->errorMessage);
            $this->assertTrue($e->isNotServiced());
        }
    }

    public function test_an_account_bolt_has_not_enabled_is_not_retried_and_says_who_can_fix_it(): void
    {
        Http::fake([
            self::TOKEN_URL => $this->tokenResponse(),
            // Bolt's guide: wrong scope or a client not enabled shows as x-bolt-error-code 503 / NOT_AUTHORIZED.
            self::SANDBOX_V2.'/rides/estimations*' => Http::response(['code' => 503, 'message' => 'NOT_AUTHORIZED'], 503, ['x-bolt-error-code' => '503', 'x-bolt-error-message' => 'NOT_AUTHORIZED']),
            self::SANDBOX.'/rides/details*' => Http::response('', 403, ['x-bolt-error-code' => '55025', 'x-bolt-error-message' => 'RIDE_BOOKER_API_OPERATOR_ACCOUNT_NOT_ACTIVE']),
        ]);
        $client = $this->boltClient();

        try {
            $client->estimate($this->stops());
            $this->fail('expected a BoltApiException');
        } catch (BoltApiException $e) {
            $this->assertFalse($e->isTransient());
            $this->assertTrue($e->isAccountProblem());
            $this->assertStringContainsString('scope ridebooker:api', $e->adminMessage());
        }
        Sleep::assertNeverSlept();

        try {
            $client->rideDetails('1001');
            $this->fail('expected a BoltApiException');
        } catch (BoltApiException $e) {
            $this->assertTrue($e->isAccountProblem());
            $this->assertStringContainsString('inactive or blocked. A new token will not help', $e->adminMessage());
        }
    }

    public function test_a_401_fetches_a_new_token_once(): void
    {
        Http::fake([
            self::TOKEN_URL => Http::sequence()
                ->push(['access_token' => 'old', 'expires_in' => 600])
                ->push(['access_token' => 'new', 'expires_in' => 600]),
            self::SANDBOX.'/rides/receipt*' => Http::sequence()
                ->push('', 401)
                ->push(['ride_id' => 1001, 'amount' => 6500, 'currency_code' => 'TZS', 'invoice_url' => 'https://inv', 'fare_breakdown' => [['type' => 'ride_fee', 'amount' => 6500]]]),
        ]);

        $receipt = $this->boltClient()->receipt('1001');

        $this->assertSame(6500.0, $receipt->amount);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'receipt') && $r->hasHeader('Authorization', 'Bearer new'));
    }

    public function test_the_cancellation_fee_is_read_from_bolts_answer_and_kept_whole(): void
    {
        // GetCancellationFeeResponse: { ride_id, amount (major units, 0 = free), currency_code }.
        Http::fake([
            self::TOKEN_URL => $this->tokenResponse(),
            self::SANDBOX.'/rides/cancellation_fee*' => Http::sequence()
                ->push(['ride_id' => 1001, 'amount' => 1500.5, 'currency_code' => 'TZS'])
                ->push(['ride_id' => 1001, 'amount' => 0, 'currency_code' => 'tzs'])
                ->push(['ride_id' => 1001]),
        ]);
        $client = $this->boltClient();

        $fee = $client->cancellationFee('1001');
        $this->assertSame([1500.5, 'TZS'], [$fee->amount, $fee->currency]);
        $free = $client->cancellationFee('1001');
        $this->assertSame([0.0, 'TZS'], [$free->amount, $free->currency]);
        $none = $client->cancellationFee('1001');
        $this->assertNull($none->amount);
        $this->assertSame(['ride_id' => 1001], $none->raw, "Bolt's answer is kept for the admin as it came");
        Http::assertSent(fn (Request $r) => $r->method() === 'GET' && str_starts_with($r->url(), self::SANDBOX.'/rides/cancellation_fee?') && $r['ride_id'] === '1001');
    }

    public function test_a_second_401_is_not_retried_again(): void
    {
        Http::fake([
            self::TOKEN_URL => Http::sequence()
                ->push(['access_token' => 'old', 'expires_in' => 600])
                ->push(['access_token' => 'new', 'expires_in' => 600])
                ->push(['access_token' => 'newer', 'expires_in' => 600]),
            self::SANDBOX.'/rides/receipt*' => Http::response('', 401),
        ]);

        try {
            $this->boltClient()->receipt('1001');
            $this->fail('A second 401 must surface.');
        } catch (BoltApiException $e) {
            $this->assertSame(401, $e->status);
            $this->assertTrue($e->isAccountProblem());
        }

        Http::assertSentCount(4); // token, receipt (401), new token, receipt (401): one retry only
    }

    public function test_dropped_connections_are_retried_then_reported_as_transient(): void
    {
        Http::fake([
            self::TOKEN_URL => $this->tokenResponse(),
            self::SANDBOX.'/rides/details?*' => Http::failedConnection('timed out'),
        ]);

        try {
            $this->boltClient()->rideDetails('1001');
            $this->fail('expected a BoltApiException');
        } catch (BoltApiException $e) {
            $this->assertNull($e->status);
            $this->assertTrue($e->isTransient());
        }
        Sleep::assertSleptTimes(2);
    }

    public function test_nothing_is_sent_without_credentials(): void
    {
        Http::fake();

        $this->expectException(BoltApiException::class);
        try {
            $this->boltClient(['client_id' => null])->estimate($this->stops());
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_cancel_and_sandbox_controls_hit_the_documented_paths(): void
    {
        Http::fake([
            self::TOKEN_URL => $this->tokenResponse(),
            '*' => Http::response(['uuid' => 'new-sandbox']),
        ]);
        $client = $this->boltClient();

        $client->cancelRide('1001');
        $client->sandboxSetState('1001', 'completed');
        $this->assertSame(['uuid' => 'new-sandbox', 'webhooks' => false], $client->sandboxCreate());

        Http::assertSent(fn (Request $r) => $r->url() === self::SANDBOX.'/rides/cancel?uuid=sandbox-uuid-1' && $r['ride_id'] === 1001);
        Http::assertSent(fn (Request $r) => $r->url() === self::SANDBOX.'/rides/control/state?uuid=sandbox-uuid-1' && $r['ride_state'] === 'COMPLETED');
        Http::assertSent(fn (Request $r) => $r->url() === self::SANDBOX.'/control/create');
    }

    private function boltClient(array $overrides = []): BoltClient
    {
        return new BoltClient([...$this->boltConfig(), ...$overrides]);
    }
}
