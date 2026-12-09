<?php

declare(strict_types=1);

namespace Modules\Cleaning\Http\Controllers\API;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Cleaning\Services\CleaningV3CustomerPreferences;
use Modules\Cleaning\Services\WorkerBookingScheduleConflictService;

final class CleaningV3CustomerPreferencesController
{
    public function __invoke(Request $request, CleaningV3CustomerPreferences $preferences): JsonResponse
    {
        $id = (int) $request->user()->id;
        return response()->json(['data' => [
            'addresses' => $preferences->addresses($id),
            'previousWorkers' => $preferences->history($id)->with(['media', 'user.media'])->get(['id', 'user_id', 'first_name', 'gender'])
                ->map(fn ($w) => ['workerId' => (int) $w->id, 'name' => (string) $w->first_name, 'gender' => (string) $w->gender, 'avatarUrl' => CleaningV3CustomerPreferences::avatarUrl($w)])->all(),
            'preferredDispatchPolicy' => 'search_window_thirds',
            'preferredDispatchHint' => 'سننبهك لاختيار بديل إذا لم يؤكد العامل، ثم نفتح الطلب تلقائياً إن لم تختر.',
        ]], 200, ['Cache-Control' => 'private, no-store']);
    }

    public function availability(
        Request $request,
        CleaningV3CustomerPreferences $preferences,
        WorkerBookingScheduleConflictService $schedule,
    ): JsonResponse {
        $validated = $request->validate([
            'visits' => ['required', 'array', 'min:1', 'max:100'],
            'visits.*.date' => ['required', 'date_format:Y-m-d'],
            'visits.*.time' => ['required', 'date_format:H:i'],
            'visits.*.durationMinutes' => ['required', 'integer', 'min:1', 'max:1410'],
        ]);
        $definitions = array_map(static fn (array $visit): array => [
            'date' => $visit['date'],
            'time' => $visit['time'],
            'hours' => $visit['durationMinutes'] / 60,
        ], $validated['visits']);
        $workers = $preferences->history((int) $request->user()->id)
            ->with('user')->get();
        return response()->json(['data' => [
            'previousWorkers' => $workers->map(static function ($worker) use ($schedule, $definitions): array {
                $active = (bool) $worker->is_active && ! (bool) $worker->is_suspended
                    && (bool) $worker->user?->is_active;
                $window = $active ? $schedule->availabilityForDefinitions($worker, $definitions) : ['available' => false, 'conflicts' => []];
                return [
                    'workerId' => (int) $worker->id,
                    'available' => $active && $window['available'],
                    'reason' => ! $active ? 'inactive' : ($window['available'] ? null : 'busy'),
                    'conflicts' => $active ? $window['conflicts'] : [],
                ];
            })->all(),
        ]], 200, ['Cache-Control' => 'private, no-store']);
    }
}
