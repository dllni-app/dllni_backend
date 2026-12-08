<?php

declare(strict_types=1);

namespace Modules\User\Http\Controllers\API;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Resturants\Models\Order;
use Modules\Resturants\Models\Restaurant;
use Modules\Resturants\Support\RestaurantOwnerContext;
use Modules\Supermarket\Models\SmOrder;
use Modules\Supermarket\Models\SmStore;
use Modules\Supermarket\Services\StoreOwnerContextService;

final class MerchantReviewController
{
    private function tables(string $section): array
    {
        return match ($section) {
            'restaurant' => ['reviews', 'restaurant_id', 'user_id', Order::class, Restaurant::class],
            'supermarket' => ['sm_reviews', 'store_id', 'customer_id', SmOrder::class, SmStore::class],
            default => abort(404),
        };
    }

    private function ownedOrder(Request $request, string $section, int $orderId, bool $lock = false)
    {
        [, , $customerColumn, $model] = $this->tables($section);
        $query = $model::query()->where($customerColumn, $request->user()->id);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->findOrFail($orderId);
    }

    public function show(Request $request, string $section, int $orderId): JsonResponse
    {
        $order = $this->ownedOrder($request, $section, $orderId);
        [$table] = $this->tables($section);
        $review = DB::table($table)->where('order_id', $orderId)
            ->where('user_id', $request->user()->id)->first();

        return response()->json(['data' => [
            'canReview' => $order->status->value === 'completed' && $review === null,
            'review' => $review ? $this->reviewPayload($review) : null,
        ]]);
    }

    public function store(Request $request, string $section, int $orderId): JsonResponse
    {
        $input = $request->validate([
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);
        return DB::transaction(function () use ($request, $section, $orderId, $input): JsonResponse {
            $order = $this->ownedOrder($request, $section, $orderId, true);
            abort_unless($order->status->value === 'completed', 409, 'يمكن تقييم الطلب بعد اكتماله فقط');
            [$table, $merchantColumn, , , $merchantModel] = $this->tables($section);
            $merchant = $merchantModel::query()->lockForUpdate()->findOrFail($order->{$merchantColumn});
            $existing = DB::table($table)->where('order_id', $orderId)
                ->where('user_id', $request->user()->id)->first();
            if ($existing) {
                return response()->json(['data' => ['canReview' => false, 'review' => $this->reviewPayload($existing)]]);
            }
            $id = DB::table($table)->insertGetId([
                $merchantColumn => $merchant->id,
                'order_id' => $orderId,
                'user_id' => $request->user()->id,
                'rating' => $input['rating'],
                'comment' => isset($input['comment']) ? trim($input['comment']) : null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $stats = DB::table($table)->where($merchantColumn, $merchant->id)
                ->selectRaw('COUNT(*) as total, AVG(rating) as average')->first();
            $merchant->update(['total_reviews' => (int) $stats->total, 'average_rating' => round((float) $stats->average, 2)]);
            $review = DB::table($table)->where('id', $id)->first();

            return response()->json(['data' => ['canReview' => false, 'review' => $this->reviewPayload($review)]], 201);
        }, 3);
    }

    public function restaurantIndex(Request $request, RestaurantOwnerContext $context): JsonResponse
    {
        return $this->ownerIndex($request, 'restaurant', $context->restaurantId());
    }

    public function supermarketIndex(Request $request, StoreOwnerContextService $context): JsonResponse
    {
        return $this->ownerIndex($request, 'supermarket', (int) $context->ownedStore()->id);
    }

    private function ownerIndex(Request $request, string $section, int $merchantId): JsonResponse
    {
        $input = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'perPage' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'rating' => ['sometimes', 'integer', 'min:1', 'max:5'],
        ]);
        [$table, $merchantColumn, , $orderModel] = $this->tables($section);
        $orderTable = (new $orderModel)->getTable();
        $base = DB::table($table)->where("$table.$merchantColumn", $merchantId);
        $stats = (clone $base)->selectRaw('COUNT(*) as total, AVG(rating) as average')->first();
        $query = (clone $base)->leftJoin('users', 'users.id', '=', "$table.user_id")
            ->leftJoin($orderTable, "$orderTable.id", '=', "$table.order_id")
            ->select("$table.*", 'users.name as customer_name', "$orderTable.order_number");
        if (isset($input['rating'])) {
            $query->where("$table.rating", $input['rating']);
        }
        $page = $query->orderByDesc("$table.id")->paginate($input['perPage'] ?? 20);
        return response()->json([
            'data' => $page->getCollection()->map(fn ($row) => $this->reviewPayload($row) + [
                'customerName' => $row->customer_name,
                'orderNumber' => $row->order_number,
            ])->values(),
            'summary' => ['total' => (int) $stats->total, 'average' => $stats->total ? round((float) $stats->average, 2) : null],
            'meta' => ['currentPage' => $page->currentPage(), 'lastPage' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    private function reviewPayload(object $row): array
    {
        return [
            'id' => (int) $row->id,
            'orderId' => (int) $row->order_id,
            'rating' => (int) $row->rating,
            'comment' => $row->comment,
            'createdAt' => $row->created_at,
        ];
    }
}
