<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\CheckoutRequest;
use App\Http\Requests\UpdateOrderStatusRequest;
use App\Http\Resources\OrderResource;
use App\Models\Conversation;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Notifications\OrderPlacedNotification;
use App\Notifications\OrderStatusUpdatedNotification;
use App\Services\Delivery\DeliveryJobService;
use App\Services\Moderation\BlockList;
use App\Services\Push\PushNotifier;
use App\Support\DeliveryAccess;
use App\Support\SafeMail;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrderController extends Controller
{
    /** Flat delivery fee in TZS when delivery_method is 'delivery'. No fee schedule is specified yet — see DECISIONS.md. */
    private const DELIVERY_FEE = 3000;

    public function __construct(
        private readonly PushNotifier $push,
        private readonly BlockList $blocks,
    ) {}

    /** The signed-in buyer's own orders. */
    public function index(Request $request): AnonymousResourceCollection
    {
        $orders = $request->user()->orders()
            ->with(['seller', 'items', 'review'])
            ->latest()
            ->paginate(20);

        return OrderResource::collection($orders);
    }

    /** Orders placed with the signed-in user's shop. */
    public function shopOrders(Request $request): AnonymousResourceCollection
    {
        $seller = $request->user()->sellerProfile()->first();
        abort_unless($seller, 403, 'Not a seller.');

        $orders = $seller->orders()
            ->with(['buyer', 'items', 'review'])
            ->latest()
            ->paginate(20);

        return OrderResource::collection($orders);
    }

    public function show(Request $request, Order $order): OrderResource
    {
        $this->authorize('view', $order);
        $order->load(['buyer', 'seller', 'items', 'review']);

        return new OrderResource($order);
    }

    public function store(CheckoutRequest $request): OrderResource|JsonResponse
    {
        $products = Product::query()
            ->visible()
            ->with('seller.user')
            ->whereIn('id', collect($request->input('items'))->pluck('product_id'))
            ->get()
            ->keyBy('id');

        // Every product can drop out of visible() between adding it to the
        // cart and checking out (hidden, shop suspended, owner banned).
        if ($products->isEmpty()) {
            throw ValidationException::withMessages(['items' => 'One or more products are unavailable.']);
        }

        // No orders between two people when either blocked the other.
        $shopOwner = $products->first()->seller?->user;
        if ($shopOwner !== null && $this->blocks->eitherBlocked($request->user(), $shopOwner)) {
            return BlockList::forbidden("You can't order from this shop.");
        }

        $order = DB::transaction(function () use ($request, $products) {
            $sellerId = $products->first()->seller_id;
            $subtotal = 0;

            foreach ($request->input('items') as $line) {
                $product = $products->get($line['product_id']);
                if (! $product) {
                    throw ValidationException::withMessages(['items' => 'One or more products are unavailable.']);
                }
                $subtotal += $product->price * $line['qty'];
            }

            // Bolt delivery orders (docs/delivery/BOLT.md): the delivery fee is
            // Bolt's estimate, set when the seller accepts and paid to Sokoni
            // separately, never added to the seller's order total. The shop's
            // return policy is copied as the buyer saw it at checkout.
            $dispatch = $request->wantsDispatch();
            $returnPolicy = $dispatch && DeliveryAccess::returnsEligible($request->user(), $request->shop())
                ? ($request->shop()->return_policy ?? 'none')
                : null;
            $deliveryFee = $request->input('delivery_method') === 'delivery' && ! $dispatch ? self::DELIVERY_FEE : 0;

            $order = $request->user()->orders()->create([
                'seller_id' => $sellerId,
                'subtotal' => $subtotal,
                'delivery_fee' => $deliveryFee,
                'total' => $subtotal + $deliveryFee,
                'delivery_method' => $request->string('delivery_method'),
                'address' => $request->string('address') ?: null,
                'delivery_phone' => $dispatch ? ($request->input('delivery_phone') ?: null) : null,
                'delivery_lat' => $request->float('delivery_lat') ?: null,
                'delivery_lng' => $request->float('delivery_lng') ?: null,
                'notes' => $request->string('notes') ?: null,
                'payment_method' => $request->string('payment_method'),
                'fulfilment' => $dispatch ? 'dispatch' : null,
                'return_policy' => $returnPolicy,
            ]);

            foreach ($request->input('items') as $line) {
                $product = $products->get($line['product_id']);
                OrderItem::query()->create([
                    'order_id' => $order->id,
                    'product_id' => $product->id,
                    'title_snapshot' => $product->title,
                    'price_snapshot' => $product->price,
                    'qty' => $line['qty'],
                ]);
            }

            // The order thread opens automatically in chat (CLAUDE.md feature 8).
            Conversation::query()->firstOrCreate(
                ['buyer_id' => $order->buyer_id, 'seller_id' => $order->seller_id, 'order_id' => $order->id],
                ['last_message_at' => now()]
            );

            $order->setRelation('conversation', $order->conversation()->first());

            return $order;
        });

        // Part 4 (client feedback): Settings' Notifications section — "orders" toggle.
        if ($order->seller->user->notify_orders) {
            $this->push->notify(
                $order->seller->user,
                'New order '.$order->code,
                'You have a new order worth TSh '.number_format($order->total).'.',
                ['order_id' => $order->id],
            );
        }
        if ($order->seller->user->email !== null) {
            SafeMail::send($order->seller->user, new OrderPlacedNotification($order));
        }

        $order->load(['buyer', 'seller', 'items']);

        return new OrderResource($order);
    }

    public function updateStatus(UpdateOrderStatusRequest $request, Order $order): OrderResource
    {
        $status = $request->string('status')->toString();

        if ($status === 'cancelled') {
            $this->authorize('cancel', $order);
        } else {
            $this->authorize('advance', $order);
        }

        if (! $order->canTransitionTo($status)) {
            throw ValidationException::withMessages([
                'status' => "Cannot move an order from '{$order->status}' to '{$status}'.",
            ]);
        }

        // A Bolt delivery order needs a shop mobile number Bolt can book with (422 with what to fix).
        if ($status === 'accepted' && DeliveryJobService::enabled()) {
            app(DeliveryJobService::class)->ensureShopPhoneForBolt($order);
        }

        // forceFill: status/timestamp columns are deliberately excluded from
        // Order's #[Fillable] (they must only change via this validated
        // transition, never via a raw mass-assignable update elsewhere).
        $order->forceFill([
            'status' => $status,
            "{$status}_at" => now(),
            ...($status === 'cancelled' ? ['cancelled_reason' => $request->string('reason')] : []),
            ...($status === 'completed' ? ['payment_status' => 'paid'] : []),
        ])->save();

        $notifyUser = $request->user()->id === $order->buyer_id ? $order->seller->user : $order->buyer;
        if ($notifyUser->notify_orders) {
            $this->push->notify(
                $notifyUser,
                'Order '.$order->code.' updated',
                "Status is now: {$status}.",
                ['order_id' => $order->id],
            );
        }
        if ($notifyUser->email !== null) {
            SafeMail::send($notifyUser, new OrderStatusUpdatedNotification($order, $status));
        }

        return new OrderResource($order->fresh(['buyer', 'seller', 'items']));
    }
}
