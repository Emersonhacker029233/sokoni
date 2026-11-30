<?php

namespace Tests\Feature\Delivery\Bolt;

use App\Models\Product;
use App\Models\User;
use App\Services\Delivery\Bolt\BoltPhone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Delivery\DeliveryTestHelpers;
use Tests\TestCase;

/**
 * Bolt's rider is the shop, and Bolt books only for a mobile number in
 * E.164 (INVALID_PHONE_NUMBER otherwise). The shop can't accept a Bolt
 * delivery order without one, and is told how to fix it.
 */
class BoltShopPhoneTest extends TestCase
{
    use DeliveryTestHelpers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDelivery();
    }

    public function test_numbers_are_tidied_to_a_tanzanian_mobile_in_e164_or_refused(): void
    {
        $this->assertSame('+255754123456', BoltPhone::mobile('+255754123456'));
        $this->assertSame('+255754123456', BoltPhone::mobile('0754 123 456'));
        $this->assertSame('+255654123456', BoltPhone::mobile('255654123456'));
        $this->assertSame('+255754123456', BoltPhone::mobile('+255 (754) 123-456'));
        $this->assertNull(BoltPhone::mobile('+255222123456'), 'a Dar landline');
        $this->assertNull(BoltPhone::mobile('+25575412345'), 'one digit short');
        $this->assertNull(BoltPhone::mobile('+254712345678'), 'not Tanzanian');
        $this->assertNull(BoltPhone::mobile(null, ''));
        $this->assertSame('+255712000111', BoltPhone::mobile('+255222123456', '+255712000111'), 'the first usable one');
    }

    public function test_a_shop_with_no_mobile_cannot_accept_a_bolt_order_and_is_told_how_to_fix_it(): void
    {
        $shop = $this->shop(['whatsapp' => null]);
        $shop->user->forceFill(['phone' => null, 'locale' => 'en'])->save();
        $order = $this->placeDispatchOrder(shop: $shop);
        $estimatesBefore = count($this->boltFareIds);

        $this->actingAs($shop->user)->patchJson("/api/orders/{$order->id}/status", ['status' => 'accepted'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'shop_phone_invalid')
            ->assertJsonPath('message', __('delivery.errors.shop_phone_invalid', [], 'en'));

        $this->assertSame('pending', $order->fresh()->status);
        $this->assertNull($order->fresh()->deliveryJob, 'the buyer is never asked to pay for a delivery Bolt cannot book');
        $this->assertSame($estimatesBefore, count($this->boltFareIds), 'Bolt is not even asked for a price');

        // A second tap: refused again, but the inbox message is not repeated.
        $this->actingAs($shop->user)->patchJson("/api/orders/{$order->id}/status", ['status' => 'accepted'])->assertStatus(422);
        $messages = $this->pushes->ofType('delivery_shop_phone');
        $this->assertCount(1, $messages);
        $this->assertSame($shop->user_id, $messages[0]['user_id']);
        $this->assertStringContainsString($order->code, $messages[0]['body']);
        $this->assertSame(1, $shop->user->appNotifications()->get()->filter(fn ($n) => ($n->data['type'] ?? null) === 'delivery_shop_phone')->count(), 'kept in the inbox');
    }

    public function test_the_refusal_is_in_the_shop_owners_language(): void
    {
        $shop = $this->shop(['whatsapp' => null]);
        $shop->user->forceFill(['phone' => null, 'locale' => 'sw'])->save();
        $order = $this->placeDispatchOrder(shop: $shop);

        $this->actingAs($shop->user)->patchJson("/api/orders/{$order->id}/status", ['status' => 'accepted'])
            ->assertStatus(422)
            ->assertJsonPath('message', __('delivery.errors.shop_phone_invalid', [], 'sw'));
        $this->assertSame(__('delivery.push.seller_fix_phone.title', [], 'sw'), $this->pushes->ofType('delivery_shop_phone')[0]['title']);
    }

    public function test_the_shops_whatsapp_number_is_used_when_the_owner_has_no_phone(): void
    {
        $shop = $this->shop(['whatsapp' => '+255688777666']);
        $shop->user->forceFill(['phone' => null])->save();

        $job = $this->bookedJob(shop: $shop);

        $this->assertSame('pending_driver', $job->status);
        $this->assertSame('+255688777666', $this->boltCreated[0]['user']['phone']);
    }

    public function test_the_owners_phone_comes_first_and_goes_to_bolt_in_e164(): void
    {
        $shop = $this->shop(['whatsapp' => '+255688777666']);
        $shop->user->forceFill(['phone' => '+255754111222'])->save();

        $this->bookedJob(shop: $shop);

        $this->assertSame('+255754111222', $this->boltCreated[0]['user']['phone']);
    }

    public function test_pickup_orders_and_a_switched_off_bolt_are_untouched(): void
    {
        $shop = $this->shop(['whatsapp' => null]);
        $shop->user->forceFill(['phone' => null])->save();
        $buyer = User::factory()->create();
        $product = Product::factory()->create(['seller_id' => $shop->id, 'price' => 10000]);

        // A pickup order with Bolt on.
        $pickup = $this->actingAs($buyer)->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'qty' => 1]],
            'delivery_method' => 'pickup',
            'payment_method' => 'cash_on_delivery',
        ])->assertCreated()->json('data.id');
        $this->actingAs($shop->user)->patchJson("/api/orders/{$pickup}/status", ['status' => 'accepted'])->assertOk();

        // Bolt switched off: a delivery order is the old flat-fee flow, accepted as before.
        config(['delivery.enabled' => false]);
        Http::fake(fn () => throw new \RuntimeException('no HTTP call may leave with BOLT_ENABLED=false'));
        $flat = $this->actingAs($buyer)->postJson('/api/orders', [
            'items' => [['product_id' => $product->id, 'qty' => 1]],
            'delivery_method' => 'delivery',
            'address' => 'Mtaa wa Uhuru 12',
            'payment_method' => 'cash_on_delivery',
            'fulfilment' => 'dispatch',
        ])->assertCreated()->json('data.id');
        $this->actingAs($shop->user)->patchJson("/api/orders/{$flat}/status", ['status' => 'accepted'])->assertOk();

        $this->assertSame([], $this->pushes->sent);
    }

    public function test_bolt_refusing_the_number_at_booking_tells_the_shop_to_fix_it_and_lets_the_buyer_retry(): void
    {
        $job = $this->paidJob();
        $this->boltFailNext('create', 400, 'RIDE_BOOKER_API_INVALID_PHONE_NUMBER');

        $job = $this->markReady($job->order);

        $this->assertSame('no_driver_found', $job->status);
        $this->assertSame('shop_phone_invalid', $job->failure_reason);
        $this->assertSame([], $this->boltCreated);
        $this->assertTrue($job->events()->where('type', 'provider_error')->exists(), 'Bolt\'s error is kept on the admin timeline');

        $seller = $job->order->seller->user;
        $buyer = $job->order->buyer;
        $this->assertSame(__('delivery.push.seller_fix_phone_booking.title', [], $seller->preferredLocale()), $this->pushes->to($seller)->last()['title']);
        $this->assertSame(__('delivery.push.buyer_shop_phone.title', [], $buyer->preferredLocale()), $this->pushes->to($buyer)->last()['title']);

        // Once fixed, the buyer books again.
        $this->actingAs($buyer)->getJson("/api/delivery/orders/{$job->order_id}")->assertJsonPath('data.actions.can_retry', true);
        $this->actingAs($buyer)->postJson("/api/delivery/orders/{$job->order_id}/retry")->assertOk()->assertJsonPath('data.status', 'pending_driver');
    }

    public function test_a_number_removed_after_accepting_is_not_sent_to_bolt(): void
    {
        $job = $this->paidJob();
        $shop = $job->order->seller;
        $shop->forceFill(['whatsapp' => null])->save();
        $shop->user->forceFill(['phone' => null])->save();

        $job = $this->markReady($job->order);

        $this->assertSame('no_driver_found', $job->status);
        $this->assertSame('shop_phone_invalid', $job->failure_reason);
        $this->assertSame([], $this->boltCreated);
    }
}
