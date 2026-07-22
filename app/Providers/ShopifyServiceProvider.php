<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class ShopifyServiceProvider extends ServiceProvider
{
    /**
     * Register services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap services.
     */
    public function boot(): void
    {
        \Shopify\Context::initialize(
        apiKey: env('SHOPIFY_API_KEY'),
        apiSecretKey: env('SHOPIFY_API_SECRET'),
        scopes: explode(',', env('SHOPIFY_API_SCOPES', '')),
        hostName: parse_url(env('SHOPIFY_APP_URL'), PHP_URL_HOST),
        sessionStorage: new \App\Services\EloquentSessionStorage(),
        apiVersion: \Shopify\ApiVersion::JANUARY_2026,
        isEmbeddedApp: true,
    );
    }
}
