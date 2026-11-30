<?php

namespace App\Http\Controllers\Api\Delivery;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureDeliveryEnabled;
use App\Models\DeliveryJob;
use App\Models\ReturnRequest;
use App\Services\Delivery\Bolt\BoltClient;
use App\Services\Delivery\Bolt\BoltStates;
use App\Services\Delivery\Bolt\BoltWebhookEvent;
use App\Services\Delivery\DeliveryJobService;
use App\Services\Delivery\DeliveryStateMachine;
use App\Services\Returns\ReturnService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * POST /api/webhooks/bolt: Bolt's ride state changes (docs/delivery/BOLT.md,
 * "Webhooks"). The 10-second poll keeps running as the safety net.
 *
 * - Auth: `Authorization: Bearer <BOLT_WEBHOOK_TOKEN>`, compared in
 *   constant time. Each server has its own token: the staging (sandbox)
 *   server's is never the production one. Empty token = the route 404s.
 * - Environment: a live server (BOLT_ENV=live) only accepts Bolt's
 *   documented source IPs and ignores every sandbox event (header
 *   `X-Bolt-Environment: Sandbox` or an `event_sandbox_id`), so a sandbox
 *   event can never touch a real delivery. A sandbox server only acts on
 *   events whose `event_sandbox_id` is its own BOLT_SANDBOX_UUID.
 * - A webhook is a notice, never the truth: Sokoni reads the ride back
 *   from Bolt (at most once per 10 s per ride, Bolt's fair-use rule) and
 *   applies that. Late, out-of-order and repeated events therefore can't
 *   move a delivery backwards; repeats (same event_id and event_type) are
 *   not even read again.
 * - Anything Sokoni doesn't use (unknown fields, ride types, states) is
 *   answered 200 and ignored, so Bolt never retries in a loop.
 */
class BoltWebhookController extends Controller
{
    private const SEEN_DAYS = 3;

    public function __invoke(Request $request, DeliveryJobService $jobs, ReturnService $returns, BoltClient $bolt, DeliveryStateMachine $stateMachine): JsonResponse
    {
        $expected = (string) config('delivery.bolt.webhook_token');
        if ($expected === '') {
            throw EnsureDeliveryEnabled::routeNotFound($request);
        }

        if (! hash_equals($expected, (string) $request->bearerToken())) {
            Log::warning('[bolt] webhook with a wrong or missing token', ['ip' => $request->ip()]);

            return response()->json(['message' => 'Unauthorized.'], 401);
        }

        $event = BoltWebhookEvent::fromRequest($request);

        if (! $bolt->isSandbox()) {
            $allowedIps = array_values(array_filter(array_map('trim', explode(',', (string) config('delivery.bolt.webhook_ips')))));
            if ($allowedIps !== [] && ! in_array($request->ip(), $allowedIps, true)) {
                Log::warning('[bolt] webhook from an IP that is not Bolt\'s', ['ip' => $request->ip()]);

                return response()->json(['message' => 'Forbidden.'], 403);
            }
            if ($event->isSandbox()) {
                Log::warning('[bolt] a sandbox webhook reached the live server and was ignored', $event->toArray());

                return $this->ignored('sandbox_event');
            }
        } elseif (! $event->isSandbox() || $event->sandboxId === null || $event->sandboxId !== (string) config('delivery.bolt.sandbox_uuid')) {
            Log::info('[bolt] webhook for another environment or sandbox ignored', $event->toArray());

            return $this->ignored('other_environment');
        }

        if ($event->rideId === null) {
            Log::info('[bolt] webhook without a ride_id ignored', $event->toArray());

            return $this->ignored('no_ride');
        }
        if ($event->rideType !== null && $event->rideType !== 'ON_DEMAND') {
            return $this->ignored('ride_type');
        }

        if ($event->eventId !== null
            && ! Cache::add('bolt:webhook:'.sha1($event->eventId.'|'.$event->eventType), true, now()->addDays(self::SEEN_DAYS))) {
            return response()->json(['received' => true, 'handled' => false, 'duplicate' => true]);
        }

        // Ride details carry no reason: the webhook is the only place Bolt says FRAUD_DETECTED.
        $fraud = $event->reason === BoltStates::FRAUD_DETECTED;
        if ($fraud) {
            Log::critical("[bolt] Bolt flagged ride {$event->rideId} as FRAUD_DETECTED. Support must review it.", $event->toArray());
            BoltStates::flagFraud($event->rideId);
        }

        $job = DeliveryJob::query()->where('provider', DeliveryJob::PROVIDER_BOLT)->where('provider_ref', $event->rideId)->first();
        if ($job !== null) {
            $stateMachine->record($job, null, 'provider', 'provider_webhook', meta: $event->toArray());
            $job = $jobs->sync($job);
            if ($fraud) {
                $jobs->rideFlaggedAsFraud($job);
            }

            return response()->json(['received' => true, 'handled' => true]);
        }

        // A return ride (customer -> shop) of a return request.
        $return = ReturnRequest::query()->where('provider', 'bolt')->where('provider_ref', $event->rideId)->first();
        if ($return !== null) {
            $returns->syncRide($return);

            return response()->json(['received' => true, 'handled' => true]);
        }

        // Not ours (or already forgotten): answer 200 so Bolt doesn't keep retrying.
        Log::info("[bolt] webhook for unknown ride {$event->rideId}");

        return $this->ignored('unknown_ride');
    }

    private function ignored(string $why): JsonResponse
    {
        return response()->json(['received' => true, 'handled' => false, 'ignored' => $why]);
    }
}
