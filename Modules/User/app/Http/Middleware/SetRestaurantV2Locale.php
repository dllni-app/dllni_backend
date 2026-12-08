<?php

declare(strict_types=1);

namespace Modules\User\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

final class SetRestaurantV2Locale
{
    public function handle(Request $request, Closure $next): Response
    {
        // The customer catalog defaults to Arabic regardless of the host locale.
        $locale = $request->getPreferredLanguage(['ar', 'en']) ?? 'ar';
        $previousLocale = App::getLocale();

        App::setLocale($locale);
        try {
            /** @var Response $response */
            $response = $next($request);
            $response->headers->set('Content-Language', $locale);
            $response->setVary('Accept-Language', false);

            return $response;
        } finally {
            App::setLocale($previousLocale);
        }
    }
}
