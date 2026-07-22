<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Shopify\Utils;

class OrderLookupService
{
    private const GENERIC_NOT_FOUND = "We couldn't find an order matching those details. Please double-check your order number and email, or contact support directly.";

    public function lookup(string $shop, ?string $loggedInCustomerId, string $orderNumber, string $email): string
    {
        $session = Utils::loadOfflineSession($shop);

        if (!$session || !$session->getAccessToken()) {
            return self::GENERIC_NOT_FOUND;
        }

        $name = str_starts_with($orderNumber, '#') ? $orderNumber : '#' . $orderNumber;

        $response = Http::withHeaders([
            'X-Shopify-Access-Token' => $session->getAccessToken(),
        ])->get("https://{$shop}/admin/api/2026-01/orders.json", [
            'name' => $name,
            'status' => 'any',
        ]);

        $orders = $response->json('orders', []);

        if (empty($orders)) {
            return self::GENERIC_NOT_FOUND;
        }

        $order = $orders[0];
        $authorized = false;

        if ($loggedInCustomerId && ($order['customer']['id'] ?? null) == $loggedInCustomerId) {
            $authorized = true;
        } elseif ($email && strtolower($order['email'] ?? '') === strtolower($email)) {
            $authorized = true;
        }

        if (!$authorized) {
            return self::GENERIC_NOT_FOUND;
        }

        $fulfillmentStatus = $order['fulfillment_status'] ?? 'unfulfilled';
        $trackingInfo = '';

        if (!empty($order['fulfillments'])) {
            $tracking = $order['fulfillments'][0]['tracking_number'] ?? null;
            $trackingUrl = $order['fulfillments'][0]['tracking_url'] ?? null;

            if ($tracking) {
                $trackingInfo = " Tracking number: {$tracking}.";
                if ($trackingUrl) {
                    $trackingInfo .= " Track it here: {$trackingUrl}";
                }
            }
        }

        $statusLabel = match ($fulfillmentStatus) {
            'fulfilled' => 'has shipped',
            'partial' => 'has partially shipped',
            default => 'is being processed and has not shipped yet',
        };

        return "Your order {$name} {$statusLabel}.{$trackingInfo}";
    }
}
