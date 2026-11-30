<?php

namespace App\Console\Commands;

use App\Models\DeliveryJob;
use App\Models\ReturnRequest;
use App\Services\Delivery\Bolt\BoltApiException;
use App\Services\Delivery\Bolt\BoltClient;
use App\Services\Delivery\DeliveryJobService;
use App\Services\Returns\ReturnService;
use Illuminate\Console\Command;

/**
 * Drives the Bolt Ride Booker SANDBOX by hand (docs/delivery/BOLT.md,
 * "Sandbox end to end"). Refuses to run with BOLT_ENV=live.
 *
 *   php artisan bolt:sandbox create                  new sandbox; put the uuid in BOLT_SANDBOX_UUID
 *   php artisan bolt:sandbox state 1001 DRIVER_ON_ROUTE_TO_CLIENT
 *   php artisan bolt:sandbox state SK7KX2M9QD COMPLETED   (an order code works too)
 *   php artisan bolt:sandbox destroy                 deletes the BOLT_SANDBOX_UUID sandbox
 *
 * `state` moves the ride as a real driver would and then syncs the Sokoni
 * delivery straight away, so the apps show it on their next poll.
 */
class BoltSandbox extends Command
{
    protected $signature = 'bolt:sandbox {action : create | state | destroy} {ride? : Bolt ride_id or Sokoni order code (state)} {state? : SEARCHING, DRIVER_ON_ROUTE_TO_CLIENT, ARRIVED_AT_CLIENT, DRIVING_WITH_CLIENT, COMPLETED, NO_DRIVER_FOUND, CANCELLED, CLIENT_DID_NOT_SHOW, PAYMENT_BOOKING_FAILED}';

    protected $description = 'Create, drive or destroy a Bolt Ride Booker sandbox';

    public function handle(BoltClient $bolt, DeliveryJobService $jobs, ReturnService $returns): int
    {
        if (! $bolt->isSandbox()) {
            $this->error('BOLT_ENV is "live". This command only works against the sandbox.');

            return self::FAILURE;
        }

        try {
            return match ($this->argument('action')) {
                'create' => $this->create($bolt),
                'state' => $this->state($bolt, $jobs, $returns),
                'destroy' => $this->destroy($bolt),
                default => $this->invalid(),
            };
        } catch (BoltApiException $e) {
            $this->error($e->adminMessage());
            foreach ($e->context() as $key => $value) {
                $this->line("  {$key}: ".(is_scalar($value) ? $value : json_encode($value)));
            }
            if ($this->argument('action') !== 'create' && self::sandboxGone($e)) {
                $uuid = (string) config('delivery.bolt.sandbox_uuid');
                $this->warn("Bolt no longer knows the sandbox BOLT_SANDBOX_UUID={$uuid}: Bolt deletes sandboxes after a while, with every ride in them.");
                $this->warn('Run `php artisan bolt:sandbox create`, put the new uuid in BOLT_SANDBOX_UUID, run `php artisan config:clear`, then book a new test delivery.');
            }

            return self::FAILURE;
        }
    }

    /**
     * A sandbox call refused for the sandbox itself rather than for a ride:
     * Bolt names the sandbox or uuid, or answers 404/410 without saying the
     * ride is missing. (Neither Bolt's guide nor its OpenAPI file gives the
     * code for an expired sandbox; these checks cover either form.)
     */
    public static function sandboxGone(BoltApiException $e): bool
    {
        return $e->is('SANDBOX', 'UUID')
            || (in_array($e->status, [404, 410], true) && ! $e->is('MISSING_ORDER'));
    }

    /**
     * Sandbox webhooks are off unless asked for when the sandbox is created
     * (Bolt's guide), so they are asked for whenever this server has a
     * BOLT_WEBHOOK_TOKEN to check them with. The token is never printed.
     */
    private function create(BoltClient $bolt): int
    {
        $wantWebhooks = filled(config('delivery.bolt.webhook_token'));
        $sandbox = $bolt->sandboxCreate(webhooks: $wantWebhooks);
        $this->info('Sandbox created. Add this line to .env, then clear the config cache:');
        $this->line("BOLT_SANDBOX_UUID={$sandbox['uuid']}");
        $this->line('');

        if (! $wantWebhooks) {
            $this->line('Sandbox webhooks: off, BOLT_WEBHOOK_TOKEN is empty. The 10-second poll tracks rides without them; to test webhooks, set the token and create a new sandbox.');
        } elseif ($sandbox['webhooks']) {
            $this->info('Sandbox webhooks: on. Sokoni takes them at '.url('/api/webhooks/bolt').' with BOLT_WEBHOOK_TOKEN, for this sandbox only.');
            $this->line('Bolt must have this sandbox URL and this server\'s token, never the production ones (docs/delivery/BOLT.md, "Webhooks").');
        } else {
            $this->warn('Sandbox webhooks: asked for, but Bolt\'s answer does not say they are on. Ask Bolt; the 10-second poll tracks rides meanwhile.');
        }

        return self::SUCCESS;
    }

    private function state(BoltClient $bolt, DeliveryJobService $jobs, ReturnService $returns): int
    {
        $ride = (string) $this->argument('ride');
        $state = strtoupper((string) $this->argument('state'));
        if ($ride === '' || $state === '') {
            $this->error('Usage: bolt:sandbox state <ride_id|order code> <STATE>');

            return self::FAILURE;
        }

        // A return ride first when asked by ride id (its order code would find the delivery instead).
        $return = ReturnRequest::query()->where('provider_ref', $ride)->first();
        $job = $return === null
            ? (DeliveryJob::query()->where('provider_ref', $ride)->first()
                ?? DeliveryJob::query()->whereHas('order', fn ($q) => $q->where('code', strtoupper($ride)))->latest('id')->first())
            : null;
        $rideId = $return?->provider_ref ?? $job?->provider_ref ?? $ride;

        $bolt->sandboxSetState($rideId, $state);
        $this->info("Ride {$rideId} is now {$state} at Bolt.");

        if ($job !== null) {
            $job = $jobs->sync($job->fresh(), force: true);
            $this->info("Sokoni delivery #{$job->id} (order {$job->order->code}) is now: {$job->status}");
        }
        if ($return !== null) {
            $return = $returns->syncRide($return->fresh(), force: true);
            $this->info("Sokoni return #{$return->id} (order {$return->order->code}) is now: {$return->status}, ride {$return->ride_status}");
        }

        return self::SUCCESS;
    }

    private function destroy(BoltClient $bolt): int
    {
        $uuid = (string) config('delivery.bolt.sandbox_uuid');
        if ($uuid === '') {
            $this->error('BOLT_SANDBOX_UUID is not set.');

            return self::FAILURE;
        }
        $bolt->sandboxDestroy($uuid);
        $this->info("Sandbox {$uuid} destroyed. Remove BOLT_SANDBOX_UUID from .env.");

        return self::SUCCESS;
    }

    private function invalid(): int
    {
        $this->error('Action must be create, state or destroy.');

        return self::FAILURE;
    }
}
