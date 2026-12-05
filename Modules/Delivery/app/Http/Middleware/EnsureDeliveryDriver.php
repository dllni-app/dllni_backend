<?php

declare(strict_types=1);

namespace Modules\Delivery\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Modules\Delivery\Models\DeliveryDriver;
use Modules\Delivery\Models\DeliveryOrder;
use Modules\Delivery\Support\DeliveryWorkEligibility;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

final class EnsureDeliveryDriver
{
    public function handle(Request $request, Closure $next): SymfonyResponse
    {
        $user = $request->user();
        if (! $user) {
            abort(Response::HTTP_UNAUTHORIZED);
        }

        $driver = DeliveryDriver::query()
            ->with('company', 'user')
            ->where('user_id', $user->id)
            ->first();

        if (! $driver) {
            abort(Response::HTTP_FORBIDDEN);
        }

        // Permit revoking the caller's own token after the active job ends,
        // even if a company restriction now prevents all operational access.
        if ($request->route()?->getControllerClass() === \Modules\Delivery\Http\Controllers\API\Driver\DriverAuthController::class
            && $request->route()?->getActionMethod() === 'logout'
            && ! DeliveryWorkEligibility::completionOnly($driver)) {
            return $next($request);
        }

        if (DeliveryWorkEligibility::independentlyRestricted($driver)) {
            return response()->json([
                'message' => 'This delivery driver account is inactive or suspended.',
            ], Response::HTTP_FORBIDDEN);
        }

        $completionOnly = DeliveryWorkEligibility::completionOnly($driver);
        if (! DeliveryWorkEligibility::mayAuthenticate($driver)) {
            return response()->json([
                'message' => 'This delivery company is inactive or suspended.',
            ], Response::HTTP_FORBIDDEN);
        }

        $request->attributes->set('deliveryDriver', $driver);
        $request->attributes->set('deliveryCompletionOnly', $completionOnly);

        if ($completionOnly) {
            // Exact action allowlist, not a generic authentication or policy bypass.
            $action = $request->route()?->getActionMethod();
            $controller = $request->route()?->getControllerClass();
            $short = $controller ? class_basename($controller) : '';
            $allowed = match ($short) {
                'DriverAuthController' => ['me', 'logout'],
                'DriverOrderController' => ['current', 'start', 'pickup', 'deliveryFailed', 'returnedToMerchant', 'deliver'],
                'DriverUiController' => ['bootstrap', 'show', 'timeline', 'arrivedPickup', 'arrivedDropoff', 'callEvent', 'registerPushToken', 'unregisterPushToken'],
                'DriverLocationController' => ['__invoke'],
                'DriverOfferController' => ['current'],
                'DriverDashboardSummaryController' => ['__invoke'],
                default => [],
            };
            $order = $request->route('order');
            if (! in_array($action, $allowed, true)
                || ($order !== null && (! $order instanceof DeliveryOrder || ! DeliveryWorkEligibility::mayOperate($driver, $order)))) {
                return response()->json(['code' => 'DELIVERY_COMPLETION_ONLY', 'message' => __('delivery_company.workspace.completion_only')], 409);
            }
        }

        return $next($request);
    }
}
