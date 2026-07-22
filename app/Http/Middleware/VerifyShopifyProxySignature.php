<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifyShopifyProxySignature
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $params = $request->query();
        $signature = $params['signature'] ?? null;
        unset($params['signature']);

        if (!$signature) {
            abort(401, 'Missing signature.');
        }

        ksort($params);

        $sortedParams = '';
        foreach ($params as $key => $value) {
            $valueStr = is_array($value) ? implode(',', $value) : $value;
            $sortedParams .= "{$key}={$valueStr}";
        }

        $calculatedSignature = hash_hmac('sha256', $sortedParams, env('SHOPIFY_API_SECRET'));

        if (!hash_equals($calculatedSignature, $signature)) {
            abort(401, 'Invalid signature.');
        }

        return $next($request);
    }
}
