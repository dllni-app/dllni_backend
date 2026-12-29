<?php

declare(strict_types=1);

use App\Http\Controllers\API\RegisterFcmTokenController;
use App\Http\Middleware\RedirectBrowserDeepLinkApiRequests;
use Illuminate\Support\Facades\Route;
use Modules\User\Http\Controllers\API\DiscoverRestaurantsController;
use Modules\User\Http\Controllers\API\LoginController;
use Modules\User\Http\Controllers\API\LoginVerifyController;
use Modules\User\Http\Controllers\API\MeController;
use Modules\User\Http\Controllers\API\RegisterController;
use Modules\User\Http\Controllers\API\ResendAccountVerificationOtpController;
use Modules\User\Http\Controllers\API\ResetPasswordConfirmController;
use Modules\User\Http\Controllers\API\ResetPasswordController;
use Modules\User\Http\Controllers\API\RestaurantCartProductsCountController;
use Modules\User\Http\Controllers\API\RestaurantGroupOrderCancelController;
use Modules\User\Http\Controllers\API\RestaurantGroupOrderItemDestroyController;
use Modules\User\Http\Controllers\API\RestaurantGroupOrderItemStoreController;
use Modules\User\Http\Controllers\API\RestaurantGroupOrderItemUpdateController;
use Modules\User\Http\Controllers\API\RestaurantGroupOrderJoinController;
use Modules\User\Http\Controllers\API\RestaurantGroupOrderMyActiveController;
use Modules\User\Http\Controllers\API\RestaurantGroupOrderPlaceController;
use Modules\User\Http\Controllers\API\RestaurantGroupOrderShowController;
use Modules\User\Http\Controllers\API\RestaurantGroupOrderStoreController;
use Modules\User\Http\Controllers\API\RestaurantGroupOrderSubmitController;
use Modules\User\Http\Controllers\API\RestaurantGroupOrderUnsubmitController;
use Modules\User\Http\Controllers\API\RestaurantGroupVoteCastBallotController;
use Modules\User\Http\Controllers\API\RestaurantGroupVoteEndController;
use Modules\User\Http\Controllers\API\RestaurantGroupVoteInviteUsersController;
use Modules\User\Http\Controllers\API\RestaurantGroupVoteMyActiveController;
use Modules\User\Http\Controllers\API\RestaurantGroupVoteShowController;
use Modules\User\Http\Controllers\API\RestaurantGroupVoteStoreController;
use Modules\User\Http\Controllers\API\RestaurantGroupVoteSuggestionsController;
use Modules\User\Http\Controllers\API\RestaurantLuckBoxOptionsController;
use Modules\User\Http\Controllers\API\RestaurantLuckBoxSuggestController;
use Modules\User\Http\Controllers\API\SmHomeFeaturedOffersController;
use Modules\User\Http\Controllers\API\SmHomeNearbyStoresController;
use Modules\User\Http\Controllers\API\SmOrderStatusController;
use Modules\User\Http\Controllers\API\SmProductShowController;
use Modules\User\Http\Controllers\API\SmProductSimilarSearchController;
use Modules\User\Http\Controllers\API\SmProductsSearchController;
use Modules\User\Http\Controllers\API\SmStoreShowController;
use Modules\User\Http\Controllers\API\SmStoresIndexController;
use Modules\User\Http\Controllers\API\UserAccountDestroyController;
use Modules\User\Http\Controllers\API\UserAccountPasswordController;
use Modules\User\Http\Controllers\API\UserAccountShowController;
use Modules\User\Http\Controllers\API\UserAccountUpdateController;
use Modules\User\Http\Controllers\API\UserAddressDestroyController;
use Modules\User\Http\Controllers\API\UserAddressIndexController;
use Modules\User\Http\Controllers\API\UserAddressPatchController;
use Modules\User\Http\Controllers\API\UserAddressSetDefaultController;
use Modules\User\Http\Controllers\API\UserAddressShowController;
use Modules\User\Http\Controllers\API\UserAddressStoreController;
use Modules\User\Http\Controllers\API\UserAddressUpdateController;
use Modules\User\Http\Controllers\API\UserCleaningBannersController;
use Modules\User\Http\Controllers\API\UserCleaningCancellationFeeController;
use Modules\User\Http\Controllers\API\UserCleaningLastHourTeamDecisionController;
use Modules\User\Http\Controllers\API\UserCleaningOpenTimeController;
use Modules\User\Http\Controllers\API\UserCleaningOrderCancelController;
use Modules\User\Http\Controllers\API\UserCleaningOrderCompletionConfirmController;
use Modules\User\Http\Controllers\API\UserCleaningOrderCompletionExtendTimeController;
use Modules\User\Http\Controllers\API\UserCleaningOrderCompletionRejectController;
use Modules\User\Http\Controllers\API\UserCleaningOrderEstimatePriceController;
use Modules\User\Http\Controllers\API\UserCleaningOrderEstimateSizeController;
use Modules\User\Http\Controllers\API\UserCleaningOrderReviewController;
use Modules\User\Http\Controllers\API\UserCleaningOrdersController;
use Modules\User\Http\Controllers\API\UserCleaningOrderShowController;
use Modules\User\Http\Controllers\API\UserCleaningOrderSosController;
use Modules\User\Http\Controllers\API\UserCleaningOrderStartVerificationConfirmController;
use Modules\User\Http\Controllers\API\UserCleaningOrderStoreController;
use Modules\User\Http\Controllers\API\UserCleaningOrderUpdateController;
use Modules\User\Http\Controllers\API\UserCleaningPreferredWorkerRejectionDecisionController;
use Modules\User\Http\Controllers\API\UserCleaningPreviousWorkersController;
use Modules\User\Http\Controllers\API\UserCleaningScheduleChangeController;
use Modules\User\Http\Controllers\API\UserCommerceCheckoutQuoteStoreController;
use Modules\User\Http\Controllers\API\UserCommerceSubmissionShowController;
use Modules\User\Http\Controllers\API\UserCouponAvailabilityCheckController;
use Modules\User\Http\Controllers\API\UserMarketingOfferShowController;
use Modules\User\Http\Controllers\API\UserMarketingOffersIndexController;
use Modules\User\Http\Controllers\API\UserNormalizeProductTextController;
use Modules\User\Http\Controllers\API\UserNotificationsDestroyAllController;
use Modules\User\Http\Controllers\API\UserNotificationsDestroyController;
use Modules\User\Http\Controllers\API\UserNotificationsIndexController;
use Modules\User\Http\Controllers\API\UserNotificationsMarkAllAsReadController;
use Modules\User\Http\Controllers\API\UserNotificationsMarkAsReadController;
use Modules\User\Http\Controllers\API\UserOrderCancelController;
use Modules\User\Http\Controllers\API\UserOrderReorderController;
use Modules\User\Http\Controllers\API\UserOrderScheduleController;
use Modules\User\Http\Controllers\API\UserOrderShowController;
use Modules\User\Http\Controllers\API\UserOrdersIndexController;
use Modules\User\Http\Controllers\API\UserOrderSlotsController;
use Modules\User\Http\Controllers\API\UserOrderTrackingController;
use Modules\User\Http\Controllers\API\UserProductDetailsController;
use Modules\User\Http\Controllers\API\UserProductFavoriteDestroyController;
use Modules\User\Http\Controllers\API\UserProductFavoritesIndexController;
use Modules\User\Http\Controllers\API\UserProductFavoriteStoreController;
use Modules\User\Http\Controllers\API\UserRestaurantActiveCouponsController;
use Modules\User\Http\Controllers\API\UserRestaurantCartItemDestroyController;
use Modules\User\Http\Controllers\API\UserRestaurantCartItemStoreController;
use Modules\User\Http\Controllers\API\UserRestaurantCartItemUpdateController;
use Modules\User\Http\Controllers\API\UserRestaurantCartShowController;
use Modules\User\Http\Controllers\API\UserRestaurantCheckoutPreviewController;
use Modules\User\Http\Controllers\API\UserRestaurantDetailsController;
use Modules\User\Http\Controllers\API\UserRestaurantFavoriteDestroyController;
use Modules\User\Http\Controllers\API\UserRestaurantFavoritesIndexController;
use Modules\User\Http\Controllers\API\UserRestaurantFavoriteStoreController;
use Modules\User\Http\Controllers\API\UserRestaurantHomeCategoriesController;
use Modules\User\Http\Controllers\API\UserRestaurantHomeExclusiveOffersController;
use Modules\User\Http\Controllers\API\UserRestaurantHomeFeaturedOffersController;
use Modules\User\Http\Controllers\API\UserRestaurantHomeLatestOrderedProductsController;
use Modules\User\Http\Controllers\API\UserRestaurantHomeNearestRestaurantsController;
use Modules\User\Http\Controllers\API\UserRestaurantHomeReorderLatestOrderProductsController;
use Modules\User\Http\Controllers\API\UserRestaurantHomeSuggestedProductsController;
use Modules\User\Http\Controllers\API\UserRestaurantMenuSectionsController;
use Modules\User\Http\Controllers\API\UserRestaurantOrderStoreController;
use Modules\User\Http\Controllers\API\UserRestaurantProductsByCategoryController;
use Modules\User\Http\Controllers\API\UserRestaurantProductsSearchController;
use Modules\User\Http\Controllers\API\UserRestaurantProductsWithOffersController;
use Modules\User\Http\Controllers\API\UserSmartSearchController;
use Modules\User\Http\Controllers\API\UserSosController;
use Modules\User\Http\Controllers\API\UserSupermarketCartDestroyController;
use Modules\User\Http\Controllers\API\UserSupermarketCartItemDestroyController;
use Modules\User\Http\Controllers\API\UserSupermarketCartItemStoreController;
use Modules\User\Http\Controllers\API\UserSupermarketCartItemUpdateController;
use Modules\User\Http\Controllers\API\UserSupermarketCartShowController;
use Modules\User\Http\Controllers\API\UserSupermarketCheckoutPreviewController;
use Modules\User\Http\Controllers\API\UserSupermarketMasterProductSearchController;
use Modules\User\Http\Controllers\API\UserSupermarketOfferShowController;
use Modules\User\Http\Controllers\API\UserSupermarketOrderStoreController;
use Modules\User\Http\Controllers\API\UserSupermarketProductFavoriteDestroyController;
use Modules\User\Http\Controllers\API\UserSupermarketProductFavoritesIndexController;
use Modules\User\Http\Controllers\API\UserSupermarketProductFavoriteStoreController;
use Modules\User\Http\Controllers\API\UserSupermarketShoppingListAddToCartController;
use Modules\User\Http\Controllers\API\UserSupermarketShoppingListDestroyController;
use Modules\User\Http\Controllers\API\UserSupermarketShoppingListIndexController;
use Modules\User\Http\Controllers\API\UserSupermarketShoppingListItemDestroyController;
use Modules\User\Http\Controllers\API\UserSupermarketShoppingListItemStoreController;
use Modules\User\Http\Controllers\API\UserSupermarketShoppingListItemUpdateController;
use Modules\User\Http\Controllers\API\UserSupermarketShoppingListShowController;
use Modules\User\Http\Controllers\API\UserSupermarketShoppingListStoreController;
use Modules\User\Http\Controllers\API\UserSupermarketShoppingListUpdateController;
use Modules\User\Http\Controllers\API\UserSupermarketStoreFavoriteDestroyController;
use Modules\User\Http\Controllers\API\UserSupermarketStoreFavoritesIndexController;
use Modules\User\Http\Controllers\API\UserSupermarketStoreFavoriteStoreController;
use Modules\User\Http\Controllers\API\VerifyAccountController;

Route::prefix('v1/user')->group(function (): void {
    Route::post('register', RegisterController::class);
    Route::post('verify-account', VerifyAccountController::class);
    Route::post('verify-account/resend', ResendAccountVerificationOtpController::class);

    Route::post('login', LoginController::class);
    Route::post('login/verify', LoginVerifyController::class);

    Route::post('reset-password', ResetPasswordController::class);
    Route::post('reset-password/confirm', ResetPasswordConfirmController::class);

    Route::prefix('supermarket/home')->group(function (): void {
        Route::get('featured-offers', SmHomeFeaturedOffersController::class);
        Route::get('nearby-stores', SmHomeNearbyStoresController::class);
    });

    Route::get('supermarket/stores', SmStoresIndexController::class);
    Route::get('supermarket/products/search', SmProductsSearchController::class);
    Route::get('supermarket/offers/{offer}', UserSupermarketOfferShowController::class)
        ->whereNumber('offer');
    Route::get('supermarket/stores/{store}', SmStoreShowController::class)
        ->middleware(RedirectBrowserDeepLinkApiRequests::class);
    Route::get('supermarket/products/{product}/similar', SmProductSimilarSearchController::class);
    Route::get('supermarket/products/{product}/compare', SmProductSimilarSearchController::class);
    Route::get('supermarket/products/{product}', SmProductShowController::class)
        ->middleware(RedirectBrowserDeepLinkApiRequests::class);

    Route::prefix('restaurants/home')->group(function (): void {
        Route::get('categories', UserRestaurantHomeCategoriesController::class);
        Route::get('featured-offers', UserRestaurantHomeFeaturedOffersController::class);
        Route::get('exclusive-offers', UserRestaurantHomeExclusiveOffersController::class);
        Route::get('nearest-restaurants', UserRestaurantHomeNearestRestaurantsController::class);
        Route::get('suggested-products', UserRestaurantHomeSuggestedProductsController::class);
    });

    Route::prefix('cleaning/home')->group(function (): void {
        Route::get('banners', UserCleaningBannersController::class);
    });

    Route::get('restaurants/products/with-offers', UserRestaurantProductsWithOffersController::class);
    Route::get('restaurants/products/search', UserRestaurantProductsSearchController::class);
    Route::get('restaurants/products/by-category/{category}', UserRestaurantProductsByCategoryController::class);

    Route::get('restaurants/discover', DiscoverRestaurantsController::class);
    Route::get('restaurants/votes/suggestions', RestaurantGroupVoteSuggestionsController::class);
    Route::get('restaurants/votes/{vote}', RestaurantGroupVoteShowController::class)
        ->whereNumber('vote')
        ->middleware(RedirectBrowserDeepLinkApiRequests::class);
    Route::get('restaurants/coupons', UserRestaurantActiveCouponsController::class);
    Route::get('restaurants/{restaurant}/menu-sections', UserRestaurantMenuSectionsController::class)->whereNumber('restaurant');
    Route::get('restaurants/{restaurant}', UserRestaurantDetailsController::class)
        ->whereNumber('restaurant')
        ->middleware(RedirectBrowserDeepLinkApiRequests::class);
    Route::get('products/{product}', UserProductDetailsController::class)
        ->middleware(RedirectBrowserDeepLinkApiRequests::class);

    Route::get('offers', UserMarketingOffersIndexController::class);
    Route::get('offers/{marketingOffer}', UserMarketingOfferShowController::class);

    Route::middleware(['auth:sanctum', App\Http\Middleware\EnsureCustomerAccount::class])->group(function (): void {

        Route::post('products/normalize-text', UserNormalizeProductTextController::class);
        Route::post('smart-search', UserSmartSearchController::class);
        Route::get('me', MeController::class);

        Route::post('coupons/check', UserCouponAvailabilityCheckController::class);

        Route::get('account', UserAccountShowController::class);
        Route::patch('account', UserAccountUpdateController::class);
        Route::put('account/password', UserAccountPasswordController::class);
        Route::delete('account', UserAccountDestroyController::class);

        Route::get('notifications', UserNotificationsIndexController::class);
        Route::patch('notifications/read-all', UserNotificationsMarkAllAsReadController::class);
        Route::delete('notifications/all', UserNotificationsDestroyAllController::class);
        Route::delete('notifications/{id}', UserNotificationsDestroyController::class);
        Route::patch('notifications/{id}/read', UserNotificationsMarkAsReadController::class);
        Route::put('notifications/token', RegisterFcmTokenController::class);

        Route::post('sos', [UserSosController::class, 'store']);

        Route::get('addresses', UserAddressIndexController::class);
        Route::post('addresses', UserAddressStoreController::class);
        Route::get('addresses/{userAddress}', UserAddressShowController::class);
        Route::patch('addresses/{userAddress}', UserAddressPatchController::class);
        Route::put('addresses/{userAddress}', UserAddressUpdateController::class);
        Route::patch('addresses/{userAddress}/set-default', UserAddressSetDefaultController::class);
        Route::delete('addresses/{userAddress}', UserAddressDestroyController::class);

        Route::get('favorites/restaurants', UserRestaurantFavoritesIndexController::class);
        Route::post('favorites/restaurants/{restaurant}', UserRestaurantFavoriteStoreController::class);
        Route::delete('favorites/restaurants/{restaurant}', UserRestaurantFavoriteDestroyController::class);

        Route::get('favorites/supermarket/stores', UserSupermarketStoreFavoritesIndexController::class);
        Route::post('favorites/supermarket/stores/{store}', UserSupermarketStoreFavoriteStoreController::class);
        Route::delete('favorites/supermarket/stores/{store}', UserSupermarketStoreFavoriteDestroyController::class);

        Route::get('favorites/supermarket/products', UserSupermarketProductFavoritesIndexController::class);
        Route::post('favorites/supermarket/products/{product}', UserSupermarketProductFavoriteStoreController::class);
        Route::delete('favorites/supermarket/products/{product}', UserSupermarketProductFavoriteDestroyController::class);

        Route::get('favorites/products', UserProductFavoritesIndexController::class);
        Route::post('favorites/products/{product}', UserProductFavoriteStoreController::class);
        Route::delete('favorites/products/{product}', UserProductFavoriteDestroyController::class);

        Route::get('cleaning/cancellation-fee', UserCleaningCancellationFeeController::class);
        Route::get('cleaning/room-types', Modules\User\Http\Controllers\API\UserCleaningRoomTypesController::class);
        Route::get('cleaning/orders', UserCleaningOrdersController::class);
        Route::post('cleaning/orders', UserCleaningOrderStoreController::class);
        Route::post('cleaning/orders/estimate-size', UserCleaningOrderEstimateSizeController::class);
        Route::get('cleaning/preferred-worker-rejection/decisions/pending', [UserCleaningPreferredWorkerRejectionDecisionController::class, 'pending']);
        Route::get('cleaning/orders/previous-workers', UserCleaningPreviousWorkersController::class);
        Route::post('cleaning/orders/materials-preview', Modules\User\Http\Controllers\API\UserCleaningMaterialsPreviewController::class);
        Route::post('cleaning/orders/estimate-price', UserCleaningOrderEstimatePriceController::class);
        Route::get('cleaning/orders/{order}', UserCleaningOrderShowController::class);
        Route::patch('cleaning/orders/{order}', UserCleaningOrderUpdateController::class);
        Route::post('cleaning/orders/{order}/last-hour-team-decision', UserCleaningLastHourTeamDecisionController::class);
        Route::post('cleaning/orders/{order}/cancel', UserCleaningOrderCancelController::class);
        Route::post('cleaning/orders/{order}/search/retry', Modules\User\Http\Controllers\API\UserCleaningOrderSearchRetryController::class);
        Route::post('cleaning/orders/{order}/preferred-worker-rejection/decision', [UserCleaningPreferredWorkerRejectionDecisionController::class, 'decide']);
        Route::post('cleaning/orders/{order}/sos', UserCleaningOrderSosController::class);
        Route::post('cleaning/orders/{order}/start-verification/confirm', UserCleaningOrderStartVerificationConfirmController::class)
            ->middleware('throttle:cleaning-start-verification');
        Route::post('cleaning/orders/{order}/completion/confirm', UserCleaningOrderCompletionConfirmController::class);
        Route::post('cleaning/orders/{order}/completion/reject', UserCleaningOrderCompletionRejectController::class);
        Route::post('cleaning/orders/{order}/completion/extend-time', UserCleaningOrderCompletionExtendTimeController::class);
        Route::get('cleaning/orders/{order}/open-time/meter', [UserCleaningOpenTimeController::class, 'meter']);
        Route::post('cleaning/orders/{order}/open-time/extensions', [UserCleaningOpenTimeController::class, 'extend']);
        Route::post('cleaning/orders/{order}/open-time/end', [UserCleaningOpenTimeController::class, 'end']);
        Route::get('cleaning/orders/{order}/sessions/{session}/open-time/meter', [UserCleaningOpenTimeController::class, 'sessionMeter']);
        Route::post('cleaning/orders/{order}/sessions/{session}/open-time/extensions', [UserCleaningOpenTimeController::class, 'extendSession']);
        Route::post('cleaning/orders/{order}/sessions/{session}/open-time/end', [UserCleaningOpenTimeController::class, 'endSession']);
        Route::get('cleaning/schedule-change-requests/{changeRequest}', [UserCleaningScheduleChangeController::class, 'show']);
        Route::get('cleaning/schedule-change-requests/{changeRequest}/replacement-options', [UserCleaningScheduleChangeController::class, 'replacementOptions']);
        Route::post('cleaning/schedule-change-requests/{changeRequest}/resolve', [UserCleaningScheduleChangeController::class, 'resolve']);
        Route::post('cleaning/orders/{order}/review', UserCleaningOrderReviewController::class);

        Route::get('orders', UserOrdersIndexController::class);
        Route::get('orders/slots', UserOrderSlotsController::class);
        Route::get('orders/{section}/{orderId}', UserOrderShowController::class);
        Route::get('orders/{section}/{orderId}/review', [\Modules\User\Http\Controllers\API\MerchantReviewController::class, 'show'])->whereIn('section', ['restaurant', 'supermarket'])->whereNumber('orderId');
        Route::post('orders/{section}/{orderId}/review', [\Modules\User\Http\Controllers\API\MerchantReviewController::class, 'store'])->whereIn('section', ['restaurant', 'supermarket'])->whereNumber('orderId')->middleware('throttle:20,1');
        Route::get('orders/{section}/{orderId}/tracking', UserOrderTrackingController::class);
        Route::post('orders/{section}/{orderId}/cancel', UserOrderCancelController::class);
        Route::post('orders/{section}/{orderId}/reorder', UserOrderReorderController::class);
        Route::patch('orders/{section}/{orderId}/schedule', UserOrderScheduleController::class);

        Route::get('commerce/submissions/{idempotencyKey}', UserCommerceSubmissionShowController::class);
        Route::post('payments', [Modules\User\Http\Controllers\API\CustomerPaymentController::class, 'store'])->middleware('throttle:20,1');
        Route::get('payments/pending', [Modules\User\Http\Controllers\API\CustomerPaymentController::class, 'pending']);
        Route::get('payments/capabilities', [Modules\User\Http\Controllers\API\CustomerPaymentController::class, 'capabilities']);
        Route::get('payments/quotes/{section}/{quoteId}', [Modules\User\Http\Controllers\API\CustomerPaymentController::class, 'forQuote'])
            ->whereIn('section', ['restaurant', 'supermarket', 'cleaning'])->whereUuid('quoteId')->middleware('throttle:60,1');
        Route::get('payments/{id}', [Modules\User\Http\Controllers\API\CustomerPaymentController::class, 'show'])->whereUuid('id');
        Route::post('payments/{id}/cancel', [Modules\User\Http\Controllers\API\CustomerPaymentController::class, 'cancel'])->whereUuid('id')->middleware('throttle:20,1');
        Route::get('fines/summary', [\Modules\User\Http\Controllers\API\CustomerFineController::class, 'summary']);
        Route::get('fines', [\Modules\User\Http\Controllers\API\CustomerFineController::class, 'index']);
        Route::post('fines/quote', [\Modules\User\Http\Controllers\API\CustomerFineController::class, 'quote'])->middleware('throttle:60,1');
        Route::get('fines/{fine}', [\Modules\User\Http\Controllers\API\CustomerFineController::class, 'show'])->whereNumber('fine');
        Route::post('commerce/checkout/quotes', UserCommerceCheckoutQuoteStoreController::class);

        Route::get('restaurants/carts', UserRestaurantCartShowController::class);
        Route::get('restaurants/carts/{cartId}', UserRestaurantCartShowController::class)->whereNumber('cartId');
        Route::post('restaurants/cart/items', UserRestaurantCartItemStoreController::class);
        Route::post('restaurants/cart/offers/{offerId}', Modules\User\Http\Controllers\API\UserRestaurantOfferAddController::class)->whereNumber('offerId');
        Route::patch('restaurants/carts/{cartId}/items/{itemId}', UserRestaurantCartItemUpdateController::class)->whereNumber(['cartId', 'itemId']);
        Route::delete('restaurants/carts/{cartId}/items/{itemId}', UserRestaurantCartItemDestroyController::class)->whereNumber(['cartId', 'itemId']);
        Route::get('restaurants/cart/products-count', RestaurantCartProductsCountController::class);
        Route::post('restaurants/carts/{cartId}/promotions/{offerId}/claim', Modules\User\Http\Controllers\API\UserRestaurantPromotionClaimController::class)->whereNumber(['cartId', 'offerId']);
        Route::post('restaurants/carts/{cartId}/checkout/preview', UserRestaurantCheckoutPreviewController::class)->whereNumber('cartId');
        Route::post('restaurants/carts/{cartId}/orders', UserRestaurantOrderStoreController::class)->whereNumber('cartId');

        Route::get('supermarket/carts', UserSupermarketCartShowController::class);
        Route::get('supermarket/carts/{cartId}', UserSupermarketCartShowController::class)->whereNumber('cartId');
        Route::delete('supermarket/carts/{cartId}', UserSupermarketCartDestroyController::class)->whereNumber('cartId');
        Route::post('supermarket/cart/items', UserSupermarketCartItemStoreController::class);
        Route::post('supermarket/cart/offers/{offerId}', [Modules\User\Http\Controllers\API\UserSupermarketPromotionController::class, 'add'])->whereNumber('offerId');
        Route::post('supermarket/carts/{cartId}/promotions/{offerId}/claim', [Modules\User\Http\Controllers\API\UserSupermarketPromotionController::class, 'claim'])->whereNumber(['cartId', 'offerId']);
        Route::patch('supermarket/carts/{cartId}/items/{itemId}', UserSupermarketCartItemUpdateController::class)->whereNumber(['cartId', 'itemId']);
        Route::delete('supermarket/carts/{cartId}/items/{itemId}', UserSupermarketCartItemDestroyController::class)->whereNumber(['cartId', 'itemId']);
        Route::get('supermarket/master-products/search', UserSupermarketMasterProductSearchController::class);
        Route::get('supermarket/shopping-lists', UserSupermarketShoppingListIndexController::class);
        Route::post('supermarket/shopping-lists', UserSupermarketShoppingListStoreController::class);
        Route::get('supermarket/shopping-lists/{shoppingList}', UserSupermarketShoppingListShowController::class)->whereNumber('shoppingList');
        Route::patch('supermarket/shopping-lists/{shoppingList}', UserSupermarketShoppingListUpdateController::class)->whereNumber('shoppingList');
        Route::delete('supermarket/shopping-lists/{shoppingList}', UserSupermarketShoppingListDestroyController::class)->whereNumber('shoppingList');
        Route::post('supermarket/shopping-lists/{shoppingList}/add-to-cart', UserSupermarketShoppingListAddToCartController::class)->whereNumber('shoppingList');
        Route::post('supermarket/shopping-lists/{shoppingList}/items', UserSupermarketShoppingListItemStoreController::class)->whereNumber('shoppingList');
        Route::patch('supermarket/shopping-lists/{shoppingList}/items/{item}', UserSupermarketShoppingListItemUpdateController::class)->whereNumber(['shoppingList', 'item']);
        Route::delete('supermarket/shopping-lists/{shoppingList}/items/{item}', UserSupermarketShoppingListItemDestroyController::class)->whereNumber(['shoppingList', 'item']);
        Route::post('supermarket/carts/{cartId}/checkout/preview', UserSupermarketCheckoutPreviewController::class)->whereNumber('cartId');
        Route::post('supermarket/carts/{cartId}/orders', UserSupermarketOrderStoreController::class)->whereNumber('cartId');
        Route::get('supermarket/orders/{order}/status', SmOrderStatusController::class)->whereNumber('order');

        Route::get('restaurants/luck-box/options', RestaurantLuckBoxOptionsController::class);
        Route::post('restaurants/luck-box/suggest', RestaurantLuckBoxSuggestController::class);
        Route::get('restaurants/home/latest-ordered-products', UserRestaurantHomeLatestOrderedProductsController::class);
        Route::post('restaurants/home/latest-ordered-products/reorder', UserRestaurantHomeReorderLatestOrderProductsController::class);

        Route::post('restaurants/votes', RestaurantGroupVoteStoreController::class);
        Route::get('restaurants/votes/active', RestaurantGroupVoteMyActiveController::class);
        Route::post('restaurants/votes/{vote}/invite', RestaurantGroupVoteInviteUsersController::class)->whereNumber('vote');
        Route::post('restaurants/votes/{vote}/ballots', RestaurantGroupVoteCastBallotController::class)->whereNumber('vote');
        Route::post('restaurants/votes/{vote}/end', RestaurantGroupVoteEndController::class)->whereNumber('vote');

        Route::post('restaurants/group-orders', RestaurantGroupOrderStoreController::class);
        Route::post('restaurants/group-orders/join', RestaurantGroupOrderJoinController::class);
        Route::get('restaurants/group-orders/active', RestaurantGroupOrderMyActiveController::class);
        Route::get('restaurants/group-orders/{groupOrder}', RestaurantGroupOrderShowController::class)
            ->whereNumber('groupOrder')
            ->middleware(RedirectBrowserDeepLinkApiRequests::class);
        Route::post('restaurants/group-orders/{groupOrder}/items', RestaurantGroupOrderItemStoreController::class)->whereNumber('groupOrder');
        Route::patch('restaurants/group-orders/{groupOrder}/items/{itemId}', RestaurantGroupOrderItemUpdateController::class)->whereNumber(['groupOrder', 'itemId']);
        Route::delete('restaurants/group-orders/{groupOrder}/items/{itemId}', RestaurantGroupOrderItemDestroyController::class)->whereNumber(['groupOrder', 'itemId']);
        Route::post('restaurants/group-orders/{groupOrder}/submit', RestaurantGroupOrderSubmitController::class)->whereNumber('groupOrder');
        Route::post('restaurants/group-orders/{groupOrder}/unsubmit', RestaurantGroupOrderUnsubmitController::class)->whereNumber('groupOrder');
        Route::post('restaurants/group-orders/{groupOrder}/cancel', RestaurantGroupOrderCancelController::class)->whereNumber('groupOrder');
        Route::post('restaurants/group-orders/{groupOrder}/place', RestaurantGroupOrderPlaceController::class)->whereNumber('groupOrder');
        Route::post('restaurants/group-orders/{groupOrder}/checkout/quotes', Modules\User\Http\Controllers\API\RestaurantGroupOrderCheckoutQuoteController::class)->whereNumber('groupOrder');
    });
});
