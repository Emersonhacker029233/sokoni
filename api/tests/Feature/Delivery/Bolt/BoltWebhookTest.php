<?php

namespace Tests\Feature\Delivery\Bolt;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Feature\Delivery\DeliveryTestHelpers;
use Tests\TestCase;

/**
 * POST /api/webhooks/bolt: Bolt's own bearer token (and source IPs on a
 * live server), sandbox events kept apart from real deliveries, and every
 * event treated as a notice to read the ride back from Bolt.
 */
class BoltWebhookTest extends TestCase
{
    use DeliveryTestHelpers;
    use RefreshDatabase;

    private const SANDBOX_HEADERS = ['X-Bolt-Environment' => 'Sandbox'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDelivery();
    }

    private function hook(array $body, ?string $token = 'hook-secret', string $ip = '18.197.164.122', array $headers = [])
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->withHeaders([...($token === null ? [] : ['Authorization' => "Bearer {$token}"]), ...$headers])
            ->postJson('/api/webhooks/bolt', $body);
    }

    /** This server talks to Bolt live (BOLT_ENV=live). */
    private function live(): void
    {
        config(['delivery.bolt.env' => 'live', 'delivery.bolt.webhook_ips' => '18.197.164.122,18.184.149.227,3.120.3.19']);
    }

    private function detailsCalls(): int
    {
        return Http::recorded(fn (Request $r) => $r->method() === 'GET' && str_contains($r->url(), '/rides/details?'))->count();
    }

    public function test_a_valid_webhook_reads_the_ride_back_from_bolt_and_moves_the_delivery(): void
    {
        $job = $this->bookedJob();
        $this->live();
        $this->boltState('1001', 'DRIVER_ON_ROUTE_TO_CLIENT');

        $this->hook(['ride_id' => 1001, 'type' => 'ON_DEMAND', 'state' => 'DRIVER_ON_ROUTE_TO_CLIENT'])
            ->assertOk()->assertJson(['received' => true, 'handled' => true]);

        $job->refresh();
        $this->assertSame('driver_assigned', $job->status);
        $this->assertSame('Seyf Driver', $job->provider_driver['name'], 'driver details come from the details call, not the webhook body');
        $this->assertSame(1, $job->events()->where('type', 'provider_webhook')->count());
    }

    public function test_bolts_documented_event_with_unknown_fields_is_read_and_answered_200(): void
    {
        $job = $this->bookedJob();
        $this->live();
        $this->boltState('1001', 'ARRIVED_AT_CLIENT');

        // Bolt's guide, ride.state_changed.v1, plus fields Bolt may add without a new version.
        $this->hook([
            'event_id' => 'ac2eb2a6-9858-4432-bc19-6eb86493590c',
            'event_type' => 'ride.state_changed.v1',
            'event_created_at' => 1792141207,
            'ride_id' => 1001,
            'type' => 'ON_DEMAND',
            'state' => 'ARRIVED_AT_CLIENT',
            'event_occurred_at' => 1792141206,
            'something_new' => ['x' => 1],
        ])->assertOk()->assertJson(['handled' => true]);

        $this->assertSame('arrived_at_shop', $job->fresh()->status);
        $meta = $job->events()->where('type', 'provider_webhook')->sole()->meta;
        $this->assertSame(['event_id' => 'ac2eb2a6-9858-4432-bc19-6eb86493590c', 'event_type' => 'ride.state_changed.v1', 'state' => 'ARRIVED_AT_CLIENT'], $meta);
    }

    public function test_a_repeated_event_is_handled_once_but_another_type_of_the_same_id_is_not_a_repeat(): void
    {
        $job = $this->bookedJob();
        $this->live();
        $event = ['event_id' => 'ev-7', 'event_type' => 'ride.state_changed.v1', 'ride_id' => 1001, 'type' => 'ON_DEMAND', 'state' => 'SEARCHING'];

        $this->hook($event)->assertOk()->assertJson(['handled' => true]);
        $this->hook($event)->assertOk()->assertJson(['handled' => false, 'duplicate' => true]);
        $this->hook([...$event, 'event_type' => 'ride.state_changed.v2'])->assertOk()->assertJson(['handled' => true]);

        $this->assertSame(2, $job->events()->where('type', 'provider_webhook')->count());
    }

    public function test_a_webhook_is_only_a_notice_its_state_is_never_applied_on_its_own(): void
    {
        $job = $this->bookedJob();
        $this->live();
        foreach (range(1, 3) as $_) {
            $this->boltFailNext('details', 503);
        }

        $this->hook(['ride_id' => 1001, 'type' => 'ON_DEMAND', 'state' => 'NO_DRIVER_FOUND'])->assertOk();
        $this->assertSame('pending_driver', $job->fresh()->status, 'Bolt could not be asked: nothing moves on the word of the webhook');

        // The 10-second tracker reads the truth.
        $this->boltState('1001', 'NO_DRIVER_FOUND');
        $this->travel(11)->seconds();
        $this->artisan('delivery:track')->assertSuccessful();
        $this->assertSame('no_driver_found', $job->fresh()->status);
    }

    public function test_late_and_out_of_order_events_never_move_a_delivery_back(): void
    {
        $job = $this->boltMoves($this->bookedJob(), 'DRIVING_WITH_CLIENT');
        $this->live();
        $this->travel(11)->seconds();

        $this->hook(['ride_id' => 1001, 'type' => 'ON_DEMAND', 'state' => 'SEARCHING'])->assertOk();
        $this->hook(['ride_id' => 1001, 'type' => 'ON_DEMAND', 'state' => 'DRIVER_ON_ROUTE_TO_CLIENT'])->assertOk();

        $this->assertSame('on_the_way', $job->fresh()->status);
    }

    public function test_a_burst_of_events_reads_the_ride_at_most_once_per_ten_seconds(): void
    {
        $this->bookedJob();
        $this->live();
        $before = $this->detailsCalls();

        foreach (['SEARCHING', 'DRIVER_ON_ROUTE_TO_CLIENT', 'SEARCHING', 'DRIVER_ON_ROUTE_TO_CLIENT'] as $i => $state) {
            $this->hook(['event_id' => "ev-{$i}", 'ride_id' => 1001, 'state' => $state])->assertOk();
        }

        $this->assertSame(1, $this->detailsCalls() - $before);
    }

    public function test_a_wrong_or_missing_token_is_refused(): void
    {
        $job = $this->bookedJob();
        $this->live();

        $this->hook(['ride_id' => 1001, 'state' => 'COMPLETED'], 'guess')->assertUnauthorized();
        $this->hook(['ride_id' => 1001, 'state' => 'COMPLETED'], null)->assertUnauthorized();

        $this->assertSame('pending_driver', $job->fresh()->status);
    }

    public function test_a_live_server_only_takes_bolts_documented_ips(): void
    {
        $job = $this->bookedJob();
        $this->live();

        $this->hook(['ride_id' => 1001, 'state' => 'COMPLETED'], ip: '203.0.113.9')->assertForbidden();
        $this->assertSame('pending_driver', $job->fresh()->status);

        $this->boltState('1001', 'ARRIVED_AT_CLIENT');
        $this->hook(['ride_id' => 1001, 'state' => 'ARRIVED_AT_CLIENT'], ip: '3.120.3.19')->assertOk();
        $this->assertSame('arrived_at_shop', $job->fresh()->status);
    }

    public function test_a_sandbox_event_never_touches_a_delivery_on_a_live_server(): void
    {
        $job = $this->bookedJob();
        $this->live();
        $this->boltState('1001', 'COMPLETED');
        $before = $this->detailsCalls();

        $this->hook(['ride_id' => 1001, 'type' => 'ON_DEMAND', 'state' => 'COMPLETED'], headers: self::SANDBOX_HEADERS)
            ->assertOk()->assertJson(['handled' => false, 'ignored' => 'sandbox_event']);
        $this->hook(['ride_id' => 1001, 'type' => 'ON_DEMAND', 'state' => 'COMPLETED', 'event_sandbox_id' => 'sandbox-uuid-1'])
            ->assertOk()->assertJson(['handled' => false, 'ignored' => 'sandbox_event']);

        $this->assertSame('pending_driver', $job->fresh()->status);
        $this->assertSame($before, $this->detailsCalls(), 'Bolt is not even asked');
        $this->assertSame(0, $job->events()->where('type', 'provider_webhook')->count());
    }

    public function test_a_sandbox_server_acts_only_on_events_of_its_own_sandbox(): void
    {
        $job = $this->bookedJob(); // BOLT_ENV=sandbox, BOLT_SANDBOX_UUID=sandbox-uuid-1
        $this->boltState('1001', 'DRIVER_ON_ROUTE_TO_CLIENT');
        $body = ['ride_id' => 1001, 'type' => 'ON_DEMAND', 'state' => 'DRIVER_ON_ROUTE_TO_CLIENT'];

        $this->hook([...$body, 'event_sandbox_id' => 'another-sandbox'], headers: self::SANDBOX_HEADERS)
            ->assertOk()->assertJson(['ignored' => 'other_environment']);
        $this->hook($body)->assertOk()->assertJson(['ignored' => 'other_environment'], 'a live event on a sandbox server');
        $this->hook([...$body], headers: self::SANDBOX_HEADERS)->assertOk()->assertJson(['ignored' => 'other_environment'], 'no sandbox id to match');
        $this->assertSame('pending_driver', $job->fresh()->status);

        // Its own sandbox, from any IP (Bolt documents source IPs for live only).
        $this->hook([...$body, 'event_sandbox_id' => 'sandbox-uuid-1'], ip: '198.51.100.4', headers: self::SANDBOX_HEADERS)
            ->assertOk()->assertJson(['handled' => true]);
        $this->assertSame('driver_assigned', $job->fresh()->status);
    }

    public function test_bolt_ending_a_ride_as_fraud_is_for_support_not_a_new_booking(): void
    {
        Log::spy();
        $job = $this->bookedJob();
        $this->live();
        // Ride details have no reason field: only the webhook says FRAUD_DETECTED.
        $this->boltState('1001', 'CANCELLED');

        $this->hook(['ride_id' => 1001, 'type' => 'ON_DEMAND', 'state' => 'CANCELLED', 'reason' => 'FRAUD_DETECTED'])->assertOk();

        $job->refresh();
        $this->assertSame('failed', $job->status);
        $this->assertSame('fraud_detected', $job->failure_reason);
        $this->actingAs($job->order->buyer)->getJson("/api/delivery/orders/{$job->order_id}")
            ->assertJsonPath('data.actions.can_retry', false);
        Log::shouldHaveReceived('critical')->withArgs(fn ($message) => str_contains($message, 'FRAUD_DETECTED'));
        Log::shouldHaveReceived('critical')->withArgs(fn ($message) => str_contains($message, 'failed: fraud_detected'));
    }

    public function test_a_fraud_reason_arriving_after_the_ride_already_failed_still_stops_a_new_booking(): void
    {
        $job = $this->boltMoves($this->bookedJob(), 'CANCELLED');
        $this->assertSame(['failed', 'provider_cancelled'], [$job->status, $job->failure_reason]);
        $this->live();

        $this->hook(['event_id' => 'e-1', 'ride_id' => 1001, 'type' => 'ON_DEMAND', 'state' => 'CANCELLED', 'reason' => 'FRAUD_DETECTED'])->assertOk();

        $job->refresh();
        $this->assertSame(['failed', 'fraud_detected'], [$job->status, $job->failure_reason]);
        $this->assertSame('provider_cancelled', $job->events()->where('type', 'provider_fraud_detected')->first()->meta['previous_reason']);
        $this->actingAs($job->order->buyer)->getJson("/api/delivery/orders/{$job->order_id}")
            ->assertJsonPath('data.actions.can_retry', false);
    }

    public function test_a_fraud_reason_waits_for_the_next_read_when_the_ride_was_read_moments_ago(): void
    {
        $job = $this->bookedJob();
        $this->live();
        $this->boltState('1001', 'CANCELLED');
        $job->forceFill(['last_polled_at' => now()])->save();

        // Within Bolt's 10 seconds: the webhook does not read the ride.
        $this->hook(['event_id' => 'e-2', 'ride_id' => 1001, 'type' => 'ON_DEMAND', 'state' => 'CANCELLED', 'reason' => 'FRAUD_DETECTED'])->assertOk();
        $this->assertSame('pending_driver', $job->fresh()->status);

        $this->travel(11)->seconds();
        $this->artisan('delivery:track')->assertSuccessful();
        $this->assertSame(['failed', 'fraud_detected'], [$job->fresh()->status, $job->fresh()->failure_reason]);
    }

    public function test_unknown_rides_other_ride_types_and_bodies_without_a_ride_are_acknowledged_and_ignored(): void
    {
        $this->live();

        $this->hook(['ride_id' => 999999, 'type' => 'ON_DEMAND', 'state' => 'COMPLETED'])->assertOk()->assertJson(['handled' => false]);
        $this->hook(['ride_id' => 1, 'type' => 'SCHEDULED', 'state' => 'SCHEDULED'])->assertOk()->assertJson(['handled' => false, 'ignored' => 'ride_type']);
        $this->hook(['type' => 'ON_DEMAND'])->assertOk()->assertJson(['handled' => false, 'ignored' => 'no_ride']);
        $this->hook(['ride_id' => ['not' => 'an id'], 'state' => 'COMPLETED'])->assertOk()->assertJson(['ignored' => 'no_ride']);
    }

    public function test_the_webhook_does_not_exist_while_bolt_is_off_or_has_no_token(): void
    {
        config(['delivery.bolt.webhook_token' => '']);
        $this->hook(['ride_id' => 1001, 'state' => 'COMPLETED'])->assertNotFound();

        config(['delivery.bolt.webhook_token' => 'hook-secret', 'delivery.enabled' => false]);
        $this->hook(['ride_id' => 1001, 'state' => 'COMPLETED'])->assertNotFound();
    }
}
