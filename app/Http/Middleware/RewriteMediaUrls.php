<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Remplace les adresses Backblaze par celles du relais (variable MEDIA_PROXY_URL). */
class RewriteMediaUrls
{
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);
        $proxy = rtrim((string) env('MEDIA_PROXY_URL', ''), '/');
        $origin = rtrim((string) env('OLD_MEDIA_URL', env('B2_PUBLIC_URL', '')), '/');

        if ($proxy !== '' && $origin !== '' && $response instanceof JsonResponse) {
            $escape = fn (string $url) => str_replace('/', '\\/', $url);
            $response->setContent(str_replace(
                [$escape($origin), $origin],
                [$escape($proxy), $proxy],
                $response->getContent()
            ));
        }

        return $response;
    }
}
