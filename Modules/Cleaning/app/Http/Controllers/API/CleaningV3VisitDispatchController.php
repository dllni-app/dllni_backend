<?php

declare(strict_types=1);

namespace Modules\Cleaning\Http\Controllers\API;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Cleaning\Models\CleaningBooking;
use Modules\Cleaning\Services\CleaningV3VisitDispatchService;
use Modules\Cleaning\Services\CleaningV3PreferredWorkerDispatchService;

final class CleaningV3VisitDispatchController
{
    public function __invoke(
        Request $request,
        int $booking,
        int $session,
        CleaningV3VisitDispatchService $dispatch,
    ): JsonResponse {
        $parent = CleaningBooking::query()->findOrFail($booking);
        abort_unless((string) ($parent->contract_version ?? '') === 'v3'
            && $request->user()?->is_active
            && (int) $request->user()->id === (int) $parent->customer_id, 404);

        $visit = $parent->sessions()->whereKey($session)->firstOrFail();

        return response()->json([
            'success' => true,
            'data' => [
                ...$dispatch->project($visit),
                'preferredWorkerDecision' => app(CleaningV3PreferredWorkerDispatchService::class)->customerState($visit),
            ],
        ], 200, ['Cache-Control' => 'private, no-store']);
    }

    public function decide(
        Request $request,
        int $booking,
        int $session,
        CleaningV3PreferredWorkerDispatchService $preferred,
    ): JsonResponse {
        $parent = CleaningBooking::query()->whereKey($booking)
            ->where('customer_id', $request->user()->id)
            ->where('contract_version', 'v3')->firstOrFail();
        abort_unless($request->user()->is_active, 404);
        $data = $request->validate([
            'workerIds' => ['present', 'array', 'max:20'],
            'workerIds.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);
        $preferred->decide($parent, $session, (int) $request->user()->id, array_map('intval', $data['workerIds']));
        return $this->__invoke($request, $booking, $session, app(CleaningV3VisitDispatchService::class));
    }
}
