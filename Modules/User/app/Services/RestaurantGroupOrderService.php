<?php

declare(strict_types=1);

namespace Modules\User\Services;

use App\Support\Broadcast\BroadcastAfterResponse;
use App\Services\DeepLinks\CanonicalDeepLinkGenerator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Resturants\Enums\OrderStatus;
use Modules\Resturants\Enums\OrderType;
use Modules\Resturants\Enums\RestaurantGroupOrderParticipantStatus;
use Modules\Resturants\Enums\RestaurantGroupOrderStatus;
use Modules\Resturants\Enums\RestaurantPickupMode;
use Modules\Resturants\Models\Modifier;
use Modules\Resturants\Models\Cart;
use Modules\Resturants\Models\Order;
use Modules\Resturants\Models\OrderItem;
use Modules\Resturants\Models\OrderStatusLog;
use Modules\Resturants\Models\Product;
use Modules\Resturants\Models\RestaurantGroupOrder;
use Modules\Resturants\Models\RestaurantGroupOrderItem;
use Modules\Resturants\Models\RestaurantGroupOrderParticipant;
use Modules\User\Events\RestaurantGroupOrderUpdated;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class RestaurantGroupOrderService
{
    private CanonicalDeepLinkGenerator $deepLinkGenerator;

    public function __construct(
        CanonicalDeepLinkGenerator $deepLinkGenerator,
    ) {
        $this->deepLinkGenerator = $deepLinkGenerator;
    }

    public function create(
        int $organizerUserId,
        int $restaurantId,
        ?string $name,
        int $durationMinutes,
    ): RestaurantGroupOrder {
        return DB::transaction(function () use ($organizerUserId, $restaurantId, $name, $durationMinutes): RestaurantGroupOrder {
            \App\Models\User::query()->whereKey($organizerUserId)->lockForUpdate()->firstOrFail();
            if (RestaurantGroupOrder::query()->where('user_id', $organizerUserId)
                ->whereIn('status', [RestaurantGroupOrderStatus::Active, RestaurantGroupOrderStatus::Placing])->exists()) {
                throw ValidationException::withMessages(['groupOrder' => ['You already have an active group order.']]);
            }
            $order = RestaurantGroupOrder::query()->create([
                'user_id' => $organizerUserId,
                'restaurant_id' => $restaurantId,
                'name' => $name,
                'share_token' => Str::lower(Str::random(32)),
                'delivery_fee_strategy' => 'organizer_pays',
                'status' => RestaurantGroupOrderStatus::Active,
                'ends_at' => now()->addMinutes($durationMinutes),
            ]);

            RestaurantGroupOrderParticipant::query()->create([
                'group_order_id' => $order->id,
                'user_id' => $organizerUserId,
                'status' => RestaurantGroupOrderParticipantStatus::Joined,
            ]);

            return $order->fresh();
        });
    }

    public function joinByToken(string $shareToken, int $userId): RestaurantGroupOrder
    {
        return DB::transaction(function () use ($shareToken, $userId): RestaurantGroupOrder {
            $order = RestaurantGroupOrder::query()->where('share_token', $shareToken)->lockForUpdate()->firstOrFail();
            $this->finalizeIfExpired($order);
            $order->refresh();
            $this->assertActive($order);
            RestaurantGroupOrderParticipant::query()->firstOrCreate([
                'group_order_id' => $order->id,
                'user_id' => $userId,
            ], [
                'status' => RestaurantGroupOrderParticipantStatus::Joined,
            ]);

            return $order->fresh();
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function activeOrdersForUser(int $userId): array
    {
        $orders = RestaurantGroupOrder::query()
            ->whereIn('status', [RestaurantGroupOrderStatus::Active, RestaurantGroupOrderStatus::Placing])
            ->where(function ($query) use ($userId): void {
                $query->where('user_id', $userId)
                    ->orWhereHas('participants', fn($q) => $q->where('user_id', $userId));
            })
            ->orderBy('ends_at')
            ->get();

        $payloads = [];

        foreach ($orders as $order) {
            $this->finalizeIfExpired($order);
            $order->refresh();

            if (in_array($order->status, [RestaurantGroupOrderStatus::Active, RestaurantGroupOrderStatus::Placing], true)) {
                $payloads[] = $this->publicPayload($order, $userId);
            }
        }

        return $payloads;
    }

    public function addItem(
        RestaurantGroupOrder $groupOrder,
        int $userId,
        int $productId,
        int $quantity,
        array $modifierIds = [],
        ?int $substituteProductId = null,
        ?string $note = null,
    ): RestaurantGroupOrderItem {
        return DB::transaction(function () use ($groupOrder, $userId, $productId, $quantity, $modifierIds, $substituteProductId, $note): RestaurantGroupOrderItem {
            $groupOrder = RestaurantGroupOrder::query()->whereKey($groupOrder->id)->lockForUpdate()->firstOrFail();
            $this->finalizeIfExpired($groupOrder);
            $groupOrder->refresh();
            $this->assertActive($groupOrder);

            $participant = $this->resolveParticipant($groupOrder, $userId);

            $product = Product::query()
                ->with(['modifierGroups.modifiers'])
                ->findOrFail($productId);

            if ((int) $product->restaurant_id !== (int) $groupOrder->restaurant_id) {
                throw ValidationException::withMessages([
                    'productId' => ['Product must belong to the group order restaurant.'],
                ]);
            }

            $this->assertOrderableLine($groupOrder, $product, $quantity, $substituteProductId);
            $modifiers = $this->validatedModifiers($product, $modifierIds);
            $modifierTotal = (float) $modifiers->sum(fn(Modifier $modifier): float => (float) ($modifier->price ?? 0));
            $basePrice = $product->effectivePrice();
            $unitPrice = $basePrice + $modifierTotal;

            $item = RestaurantGroupOrderItem::query()->create([
                'group_order_id' => $groupOrder->id,
                'participant_id' => $participant->id,
                'product_id' => $product->id,
                'substitute_product_id' => $substituteProductId,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'total_price' => $unitPrice * $quantity,
                'special_instructions' => $note,
            ]);

            if ($modifiers->isNotEmpty()) {
                $item->modifiers()->attach(
                    $modifiers->mapWithKeys(fn(Modifier $modifier): array => [
                        $modifier->id => ['price' => (float) ($modifier->price ?? 0)],
                    ])->all()
                );
            }

            if ($participant->status === RestaurantGroupOrderParticipantStatus::Submitted) {
                $participant->update([
                    'status' => RestaurantGroupOrderParticipantStatus::Joined,
                    'submitted_at' => null,
                ]);
            }

            return $item;
        });
    }

    public function updateItem(
        RestaurantGroupOrder $groupOrder,
        int $userId,
        int $itemId,
        int $quantity,
        array $modifierIds = [],
        ?int $substituteProductId = null,
        ?string $note = null,
    ): RestaurantGroupOrderItem {
        return DB::transaction(function () use ($groupOrder, $userId, $itemId, $quantity, $modifierIds, $substituteProductId, $note): RestaurantGroupOrderItem {
            $groupOrder = RestaurantGroupOrder::query()->whereKey($groupOrder->id)->lockForUpdate()->firstOrFail();
            $this->finalizeIfExpired($groupOrder);
            $groupOrder->refresh();
            $this->assertActive($groupOrder);

            $participant = $this->resolveParticipant($groupOrder, $userId, false);

            $item = RestaurantGroupOrderItem::query()
                ->whereKey($itemId)
                ->where('group_order_id', $groupOrder->id)
                ->where('participant_id', $participant->id)
                ->with(['product.modifierGroups.modifiers'])
                ->firstOrFail();

            $product = $item->product;
            $this->assertOrderableLine($groupOrder, $product, $quantity, $substituteProductId, $item->id);
            $modifiers = $this->validatedModifiers($product, $modifierIds);
            $modifierTotal = (float) $modifiers->sum(fn(Modifier $modifier): float => (float) ($modifier->price ?? 0));
            $basePrice = $product->effectivePrice();
            $unitPrice = $basePrice + $modifierTotal;

            $item->update([
                'quantity' => $quantity,
                'substitute_product_id' => $substituteProductId,
                'unit_price' => $unitPrice,
                'total_price' => $unitPrice * $quantity,
                'special_instructions' => $note,
            ]);

            $item->modifiers()->detach();
            if ($modifiers->isNotEmpty()) {
                $item->modifiers()->attach(
                    $modifiers->mapWithKeys(fn(Modifier $modifier): array => [
                        $modifier->id => ['price' => (float) ($modifier->price ?? 0)],
                    ])->all()
                );
            }

            if ($participant->status === RestaurantGroupOrderParticipantStatus::Submitted) {
                $participant->update([
                    'status' => RestaurantGroupOrderParticipantStatus::Joined,
                    'submitted_at' => null,
                ]);
            }

            return $item;
        });
    }

    public function deleteItem(RestaurantGroupOrder $groupOrder, int $userId, int $itemId): void
    {
        DB::transaction(function () use ($groupOrder, $userId, $itemId): void {
            $groupOrder = RestaurantGroupOrder::query()->whereKey($groupOrder->id)->lockForUpdate()->firstOrFail();
            $this->finalizeIfExpired($groupOrder);
            $groupOrder->refresh();
            $this->assertActive($groupOrder);

            $participant = $this->resolveParticipant($groupOrder, $userId, false);

            $item = RestaurantGroupOrderItem::query()
                ->whereKey($itemId)
                ->where('group_order_id', $groupOrder->id)
                ->where('participant_id', $participant->id)
                ->firstOrFail();

            $item->delete();

            if ($participant->status === RestaurantGroupOrderParticipantStatus::Submitted) {
                $participant->update([
                    'status' => RestaurantGroupOrderParticipantStatus::Joined,
                    'submitted_at' => null,
                ]);
            }
        });
    }

    public function setParticipantSubmission(RestaurantGroupOrder $groupOrder, int $userId, bool $submitted): RestaurantGroupOrder
    {
        DB::transaction(function () use ($groupOrder, $userId, $submitted): void {
            $locked = RestaurantGroupOrder::query()->whereKey($groupOrder->id)->lockForUpdate()->firstOrFail();
            $this->finalizeIfExpired($locked);
            $locked->refresh();
            $this->assertActive($locked);

            $participant = $this->resolveParticipant($locked, $userId, false);

            $itemCount = RestaurantGroupOrderItem::query()
                ->where('group_order_id', $locked->id)
                ->where('participant_id', $participant->id)
                ->count();

            if ($submitted && $itemCount === 0) {
                throw ValidationException::withMessages([
                    'items' => ['Add at least one item before confirming participation.'],
                ]);
            }

            $participant->update([
                'status' => $submitted
                    ? RestaurantGroupOrderParticipantStatus::Submitted
                    : RestaurantGroupOrderParticipantStatus::Joined,
                'submitted_at' => $submitted ? now() : null,
            ]);

            if ($submitted) {
                $this->attemptPlacement($locked, false);
            }
        });

        return $groupOrder->fresh();
    }

    public function cancel(RestaurantGroupOrder $groupOrder, int $actorUserId): RestaurantGroupOrder
    {
        DB::transaction(function () use ($groupOrder, $actorUserId): void {
            $locked = RestaurantGroupOrder::query()->whereKey($groupOrder->id)->lockForUpdate()->firstOrFail();
            $this->assertOrganizer($locked, $actorUserId);

            if ($locked->status === RestaurantGroupOrderStatus::Placing) {
                $cart = Cart::query()->where('group_checkout_scope', $locked->id)->lockForUpdate()->first();
                if ($cart?->payment_hold_checkout_id !== null) {
                    throw new ConflictHttpException('PAYMENT_ALREADY_PENDING');
                }
                if ($cart !== null) {
                    // Only this server-created projection is discarded; group history and personal cart remain.
                    DB::table('carts')->where('id', $cart->id)->delete();
                }
                $locked->update(['status' => RestaurantGroupOrderStatus::Cancelled, 'cancelled_at' => now()]);
                return;
            }

            if ($locked->status !== RestaurantGroupOrderStatus::Active) {
                throw ValidationException::withMessages([
                    'groupOrder' => ['Only active group orders can be cancelled.'],
                ]);
            }

            $locked->update([
                'status' => RestaurantGroupOrderStatus::Cancelled,
                'cancelled_at' => now(),
            ]);
        });

        return $groupOrder->fresh();
    }

    public function placeNow(RestaurantGroupOrder $groupOrder, ?int $actorUserId = null): RestaurantGroupOrder
    {
        if (CommercePaymentAdmission::required() || $groupOrder->status === RestaurantGroupOrderStatus::Placing) {
            abort(409, 'PAYMENT_GROUP_REVIEW_REQUIRED');
        }
        DB::transaction(function () use ($groupOrder, $actorUserId): void {
            $locked = RestaurantGroupOrder::query()->whereKey($groupOrder->id)->lockForUpdate()->firstOrFail();

            if ($actorUserId !== null) {
                $this->assertOrganizer($locked, $actorUserId);
            }

            $this->attemptPlacement($locked, true);
        });

        return $groupOrder->fresh();
    }

    /** The organizer explicitly reviews the frozen selections using normal checkout pricing. */
    public function reviewCheckout(int $groupId, int $userId, array $selection): array
    {
        if (! CommercePaymentAdmission::required()) {
            abort(503, 'PAYMENT_UNAVAILABLE');
        }

        return DB::transaction(function () use ($groupId, $userId, $selection): array {
            $group = RestaurantGroupOrder::query()->whereKey($groupId)->lockForUpdate()->firstOrFail();
            $this->assertOrganizer($group, $userId);
            if (! in_array($group->status, [RestaurantGroupOrderStatus::Active, RestaurantGroupOrderStatus::Placing], true)) {
                throw new ConflictHttpException('PAYMENT_GROUP_NOT_AVAILABLE');
            }
            $group->load('items.modifiers');
            if ($group->items->isEmpty()) {
                throw ValidationException::withMessages(['groupOrder' => ['Add at least one item before checkout.']]);
            }
            $cart = Cart::query()->where('user_id', $userId)->where('restaurant_id', $group->restaurant_id)
                ->where('group_checkout_scope', $group->id)->lockForUpdate()->first();
            if ($cart?->payment_hold_checkout_id !== null) {
                throw new ConflictHttpException('PAYMENT_ALREADY_PENDING');
            }
            if ($cart === null) {
                $cart = new Cart(['user_id' => $userId, 'restaurant_id' => $group->restaurant_id]);
                $cart->forceFill(['group_checkout_scope' => $group->id, 'revision' => 1])->save();
                // Projection only. The existing group items remain authoritative selections,
                // and the existing restaurant pricing service owns every monetary calculation.
                foreach ($group->items->sortBy('id') as $item) {
                    $cartItemId = DB::table('cart_items')->insertGetId([
                        'cart_id' => $cart->id, 'product_id' => $item->product_id,
                        'substitute_product_id' => $item->substitute_product_id,
                        'quantity' => $item->quantity, 'unit_price' => $item->unit_price,
                        'total_price' => $item->total_price, 'special_instructions' => $item->special_instructions,
                        'signature_hash' => hash('sha256', 'group:'.$group->id.':'.$item->id),
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                    foreach ($item->modifiers as $modifier) {
                        DB::table('cart_item_modifier')->insert([
                            'cart_item_id' => $cartItemId, 'modifier_id' => $modifier->id,
                            'price' => $modifier->pivot->price, 'created_at' => now(), 'updated_at' => now(),
                        ]);
                    }
                }
            }
            $group->update(['status' => RestaurantGroupOrderStatus::Placing]);
            $preview = app(UserRestaurantCheckoutPipelineService::class)->preview($userId, (int) $cart->id, ...$selection);
            $quote = app(CommerceCheckoutQuoteService::class)->issue(
                $userId, 'restaurant', (int) $cart->id, $selection, $preview['amounts'], $preview['pricingFingerprint'] ?? null,
            );

            return array_merge($preview, $quote, ['groupOrderId' => $group->id]);
        }, 3);
    }

    public function finalizeIfExpired(RestaurantGroupOrder $groupOrder): void
    {
        if ($groupOrder->status !== RestaurantGroupOrderStatus::Active) {
            return;
        }

        if (now()->lessThanOrEqualTo($groupOrder->ends_at)) {
            return;
        }

        DB::transaction(function () use ($groupOrder): void {
            $locked = RestaurantGroupOrder::query()->whereKey($groupOrder->id)->lockForUpdate()->first();

            if (! $locked) {
                return;
            }

            $before = $locked->status;

            $this->attemptPlacement($locked, true);

            $locked->refresh();

            if ($before !== $locked->status) {
                $this->dispatchUpdate($locked);
            }
        });
    }

    public function processExpiredActiveOrders(): int
    {
        $ids = RestaurantGroupOrder::query()
            ->where('status', RestaurantGroupOrderStatus::Active)
            ->where('ends_at', '<=', now())
            ->pluck('id')
            ->all();

        foreach ($ids as $id) {
            $groupOrder = RestaurantGroupOrder::query()->find($id);
            if ($groupOrder) {
                $this->finalizeIfExpired($groupOrder);
            }
        }

        return count($ids);
    }

    /**
     * @return array<string, mixed>
     */
    public function publicPayload(RestaurantGroupOrder $groupOrder, int $currentUserId): array
    {
        $this->finalizeIfExpired($groupOrder);

        $groupOrder->refresh();
        $groupOrder->load([
            'restaurant',
            'organizer:id,name',
            'participants.user:id,name',
            'participants.items.product:id,name',
            'participants.items.modifiers:id,name',
            'placedOrder',
        ]);

        $this->assertParticipantOrOrganizer($groupOrder, $currentUserId);

        $participantRows = $groupOrder->participants
            ->sortBy('id')
            ->values()
            ->map(function (RestaurantGroupOrderParticipant $participant): array {
                $subtotal = (float) $participant->items->sum(fn(RestaurantGroupOrderItem $item): float => (float) ($item->total_price ?? 0));

                $items = $participant->items
                    ->sortBy('id')
                    ->values()
                    ->map(function (RestaurantGroupOrderItem $item): array {
                        return [
                            'id' => $item->id,
                            'productId' => $item->product_id,
                            'name' => $item->product?->name,
                            'quantity' => $item->quantity,
                            'unitPrice' => (float) ($item->unit_price ?? 0),
                            'totalPrice' => (float) ($item->total_price ?? 0),
                            'modifierIds' => $item->modifiers->pluck('id')->map(fn($id): int => (int) $id)->values()->all(),
                            'note' => $item->special_instructions,
                        ];
                    })
                    ->all();

                return [
                    'participantId' => $participant->id,
                    'userId' => $participant->user_id,
                    'name' => $participant->user?->name,
                    'status' => $participant->status->value,
                    'hasResponded' => $participant->status === RestaurantGroupOrderParticipantStatus::Submitted,
                    'submittedAt' => $participant->submitted_at?->toIso8601String(),
                    'subtotal' => round($subtotal, 2),
                    'itemsCount' => count($items),
                    'items' => $items,
                ];
            })
            ->all();

        $participantsCount = count($participantRows);
        $respondedCount = (int) collect($participantRows)->where('hasResponded', true)->count();
        $itemsCount = (int) collect($participantRows)->sum('itemsCount');
        $subtotal = (float) collect($participantRows)->sum('subtotal');

        $secondsRemaining = 0;
        if ($groupOrder->status === RestaurantGroupOrderStatus::Active) {
            $secondsRemaining = max(0, (int) ($groupOrder->ends_at->getTimestamp() - now()->getTimestamp()));
        }

        return [
            'groupOrder' => [
                'id' => $groupOrder->id,
                'name' => $groupOrder->name,
                'status' => $groupOrder->status->value,
                'restaurantId' => $groupOrder->restaurant_id,
                'restaurantName' => $groupOrder->restaurant?->name,
                'shareToken' => $groupOrder->share_token,
                'shareUrl' => $this->deepLinkGenerator->groupOrder((string) $groupOrder->share_token),
                'deliveryFeeStrategy' => $groupOrder->delivery_fee_strategy,
                'endsAt' => $groupOrder->ends_at->toIso8601String(),
                'secondsRemaining' => $secondsRemaining,
                'creatorUserId' => $groupOrder->user_id,
                'isCreator' => $currentUserId === (int) $groupOrder->user_id,
                'placedOrderId' => $groupOrder->placed_order_id,
                'placedAt' => $groupOrder->placed_at?->toIso8601String(),
                'createdAt' => $groupOrder->created_at?->toIso8601String(),
                'requiresOrganizerPayment' => CommercePaymentAdmission::required()
                    && $groupOrder->status === RestaurantGroupOrderStatus::Placing,
            ],
            'participants' => $participantRows,
            'counts' => [
                'participants' => $participantsCount,
                'responded' => $respondedCount,
                'pending' => max(0, $participantsCount - $respondedCount),
                'items' => $itemsCount,
            ],
            'amounts' => [
                'subtotal' => round($subtotal, 2),
                'deliveryFee' => 0.0,
                'total' => round($subtotal, 2),
            ],
        ];
    }

    private function assertActive(RestaurantGroupOrder $groupOrder): void
    {
        if ($groupOrder->status !== RestaurantGroupOrderStatus::Active) {
            throw ValidationException::withMessages([
                'groupOrder' => ['This group order is no longer active.'],
            ]);
        }
    }

    private function assertOrganizer(RestaurantGroupOrder $groupOrder, int $actorUserId): void
    {
        if ((int) $groupOrder->user_id !== $actorUserId) {
            throw ValidationException::withMessages([
                'groupOrder' => ['Only the organizer can perform this action.'],
            ]);
        }
    }

    private function assertParticipantOrOrganizer(RestaurantGroupOrder $groupOrder, int $currentUserId): void
    {
        if ((int) $groupOrder->user_id === $currentUserId) {
            return;
        }

        $isParticipant = RestaurantGroupOrderParticipant::query()
            ->where('group_order_id', $groupOrder->id)
            ->where('user_id', $currentUserId)
            ->exists();

        if (! $isParticipant) {
            throw ValidationException::withMessages([
                'groupOrder' => ['You are not a participant in this group order.'],
            ]);
        }
    }

    private function resolveParticipant(RestaurantGroupOrder $groupOrder, int $userId, bool $createIfMissing = true): RestaurantGroupOrderParticipant
    {
        $participant = RestaurantGroupOrderParticipant::query()
            ->where('group_order_id', $groupOrder->id)
            ->where('user_id', $userId)
            ->first();

        if ($participant) {
            return $participant;
        }

        if (! $createIfMissing) {
            throw ValidationException::withMessages([
                'groupOrder' => ['Join this group order first.'],
            ]);
        }

        return RestaurantGroupOrderParticipant::query()->create([
            'group_order_id' => $groupOrder->id,
            'user_id' => $userId,
            'status' => RestaurantGroupOrderParticipantStatus::Joined,
        ]);
    }

    /**
     * @param  array<int>  $modifierIds
     * @return \Illuminate\Support\Collection<int, Modifier>
     */
    private function validatedModifiers(Product $product, array $modifierIds)
    {
        $modifierIds = array_values(array_unique(array_map('intval', $modifierIds)));

        $allowedIds = $product->modifierGroups
            ->flatMap(fn($group) => $group->modifiers->pluck('id'))
            ->unique()
            ->values()
            ->all();

        if (array_diff($modifierIds, $allowedIds) !== []) {
            throw ValidationException::withMessages([
                'modifierIds' => ['Some modifiers are not allowed for this product.'],
            ]);
        }
        foreach ($product->modifierGroups as $group) {
            $selected = count(array_intersect($modifierIds, $group->modifiers->pluck('id')->map(fn ($id) => (int) $id)->all()));
            $minimum = max((int) $group->min_selections, $group->is_required ? 1 : 0);
            if ($selected < $minimum || $selected > (int) $group->max_selections) {
                throw ValidationException::withMessages(['modifierIds' => ['Select the required number of choices for each modifier group.']]);
            }
        }

        return Modifier::query()->whereIn('id', $modifierIds)->get();
    }

    private function assertOrderableLine(RestaurantGroupOrder $groupOrder, Product $product, int $quantity, ?int $substituteId, ?int $exceptItemId = null): void
    {
        $available = RestaurantFoodEligibility::browsableProducts(Product::query())
            ->whereKey($product->id)->where('restaurant_id', $groupOrder->restaurant_id)
            ->whereHas('restaurant', fn ($query) => $query->where('is_active', true)->where('is_temporarily_closed', false)
                ->where(fn ($active) => $active->whereNull('suspension_until')->orWhere('suspension_until', '<=', now())))
            ->lockForUpdate()->first();
        $otherQuantity = RestaurantGroupOrderItem::query()->where('group_order_id', $groupOrder->id)
            ->where('product_id', $product->id)
            ->when($exceptItemId !== null, fn ($q) => $q->whereKeyNot($exceptItemId))
            ->sum('quantity');
        if ($available === null || $quantity < 1 || $otherQuantity + $quantity > (int) $available->stock_quantity) {
            throw ValidationException::withMessages(['productId' => ['This product is no longer orderable in the requested quantity.']]);
        }
        if ($substituteId !== null && ($substituteId === $product->id || !RestaurantFoodEligibility::browsableProducts(Product::query())
            ->whereKey($substituteId)->where('restaurant_id', $groupOrder->restaurant_id)->where('stock_quantity', '>', 0)->exists()
            || !DB::table('restaurant_product_substitutions')->where('restaurant_id', $groupOrder->restaurant_id)
                ->where('product_id', $product->id)->where('substitute_product_id', $substituteId)->exists())) {
            throw ValidationException::withMessages(['substituteProductId' => ['Choose an available configured substitute.']]);
        }
    }

    private function attemptPlacement(RestaurantGroupOrder $groupOrder, bool $force): void
    {
        if (CommercePaymentAdmission::required()) {
            if ($groupOrder->status !== RestaurantGroupOrderStatus::Active) {
                return;
            }
            $groupOrder->load(['participants', 'items']);
            $allSubmitted = $groupOrder->participants->isNotEmpty() && $groupOrder->participants->every(
                fn (RestaurantGroupOrderParticipant $participant): bool => $participant->status === RestaurantGroupOrderParticipantStatus::Submitted,
            );
            if ($force || $allSubmitted) {
                $groupOrder->update(['status' => $groupOrder->items->isEmpty()
                    ? RestaurantGroupOrderStatus::Expired : RestaurantGroupOrderStatus::Placing]);
            }
            return;
        }
        if (
            $groupOrder->status === RestaurantGroupOrderStatus::Placed
            || $groupOrder->status === RestaurantGroupOrderStatus::Placing
            || $groupOrder->status === RestaurantGroupOrderStatus::Cancelled
            || $groupOrder->status === RestaurantGroupOrderStatus::Expired
        ) {
            return;
        }

        $groupOrder->load(['participants', 'items.modifiers']);

        $participantsCount = $groupOrder->participants->count();
        $allSubmitted = $participantsCount > 0
            && $groupOrder->participants->every(
                fn(RestaurantGroupOrderParticipant $participant): bool =>
                $participant->status === RestaurantGroupOrderParticipantStatus::Submitted
            );

        $canPlace = $force || $allSubmitted;

        if (! $canPlace) {
            return;
        }

        if ($groupOrder->items->isEmpty()) {
            $groupOrder->update([
                'status' => RestaurantGroupOrderStatus::Expired,
            ]);

            return;
        }

        // Revalidate the current catalog before turning group selections into
        // an order. Never silently purchase a stale or repriced line.
        try {
            $products = Product::query()->whereIn('id', $groupOrder->items->pluck('product_id')->unique())
                ->orderBy('id')->lockForUpdate()->with(['modifierGroups.modifiers', 'offers'])->get()->keyBy('id');
            foreach ($groupOrder->items as $item) {
                $product = $products->get($item->product_id);
                if ($product === null) throw ValidationException::withMessages(['productId' => ['A selected product is missing.']]);
                $this->assertOrderableLine($groupOrder, $product, (int) $item->quantity, $item->substitute_product_id, $item->id);
                $modifiers = $this->validatedModifiers($product, $item->modifiers->pluck('id')->all());
                $price = $product->effectivePrice() + (float) $modifiers->sum('price');
                if (abs($price - (float) $item->unit_price) > 0.009) {
                    throw ValidationException::withMessages(['productId' => ['A selected product price has changed. Review the group order.']]);
                }
            }
        } catch (ValidationException $exception) {
            if (now()->greaterThan($groupOrder->ends_at)) {
                $groupOrder->update(['status' => RestaurantGroupOrderStatus::Expired]);
                return;
            }
            throw $exception;
        }

        $groupOrder->update([
            'status' => RestaurantGroupOrderStatus::Placing,
        ]);

        $subtotal = (float) $groupOrder->items->sum(fn(RestaurantGroupOrderItem $item): float => (float) ($item->total_price ?? 0));
        $totalAmount = $subtotal;

        $order = Order::query()->create([
            'user_id' => $groupOrder->user_id,
            'restaurant_id' => $groupOrder->restaurant_id,
            'promo_code_id' => null,
            'order_number' => 'GRP-' . mb_strtoupper(Str::random(8)) . '-' . random_int(1000, 9999),
            'status' => OrderStatus::Pending->value,
            'order_type' => OrderType::Delivery->value,
            'pickup_mode' => RestaurantPickupMode::ImmediatePickup->value,
            'pickup_scheduled_for' => null,
            'subtotal' => $subtotal,
            'discount_amount' => 0,
            'tax_amount' => 0,
            'service_fee' => 0,
            'total_amount' => $totalAmount,
            'special_instructions' => 'Generated from group order #' . $groupOrder->id,
        ]);

        foreach ($groupOrder->items as $groupItem) {
            $orderItem = OrderItem::query()->create([
                'order_id' => $order->id,
                'product_id' => $groupItem->product_id,
                'substitute_product_id' => $groupItem->substitute_product_id,
                'quantity' => $groupItem->quantity,
                'unit_price' => $groupItem->unit_price,
                'total_price' => $groupItem->total_price,
                'special_instructions' => $groupItem->special_instructions,
            ]);

            $modifierRows = DB::table('restaurant_group_order_item_modifier')
                ->where('group_order_item_id', $groupItem->id)
                ->get(['modifier_id', 'price'])
                ->map(fn($row): array => [
                    'order_item_id' => $orderItem->id,
                    'modifier_id' => (int) $row->modifier_id,
                    'price' => (float) $row->price,
                    'created_at' => now(),
                    'updated_at' => now(),
                ])
                ->all();

            if ($modifierRows !== []) {
                DB::table('order_item_modifier')->insert($modifierRows);
            }
        }

        OrderStatusLog::query()->firstOrCreate([
            'order_id' => $order->id,
            'to_status' => OrderStatus::Pending->value,
        ], [
            'from_status' => null,
            'note' => 'Order placed by group order flow.',
        ]);

        $groupOrder->update([
            'status' => RestaurantGroupOrderStatus::Placed,
            'placed_order_id' => $order->id,
            'placed_at' => now(),
        ]);
    }

    private function dispatchUpdate(RestaurantGroupOrder $groupOrder): void
    {
        $payload = $this->publicPayload($groupOrder, (int) $groupOrder->user_id);
        BroadcastAfterResponse::send(new RestaurantGroupOrderUpdated($groupOrder, $payload));
    }
}
