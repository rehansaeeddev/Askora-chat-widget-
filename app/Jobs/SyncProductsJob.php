<?php

namespace App\Jobs;

use App\Models\WidgetSettings;
use App\Services\ChatAnswerResolver;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Shopify\Utils;

class SyncProductsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public string $shop)
    {
    }

    public function handle(): void
    {
        $session = Utils::loadOfflineSession($this->shop);

        if (!$session || !$session->getAccessToken()) {
            WidgetSettings::where('shop', $this->shop)->update([
                'sync_status' => 'idle',
            ]);
            return;
        }

        $token = $session->getAccessToken();
        $currency = $this->fetchShopCurrency($token);

        WidgetSettings::updateOrCreate(['shop' => $this->shop], ['currency' => $currency]);

        $this->syncProducts($token, $currency);
        $this->syncPolicies($token);

        WidgetSettings::where('shop', $this->shop)->update([
            'sync_status' => 'done',
            'last_synced_at' => now(),
        ]);
    }

    private function fetchShopCurrency(string $token): string
    {
        $response = Http::withHeaders([
            'X-Shopify-Access-Token' => $token,
        ])->get("https://{$this->shop}/admin/api/2026-01/shop.json");

        return $response->json('shop.currency') ?? 'USD';
    }

    private function syncProducts(string $token, string $currency): void
    {
        $response = Http::withHeaders([
            'X-Shopify-Access-Token' => $token,
        ])->get("https://{$this->shop}/admin/api/2026-01/products.json", [
            'limit' => 250,
            // Without this, Shopify also returns draft/archived products -
            // ones that never appear on the storefront - and they'd get
            // synced and counted right alongside real, visible products.
            'status' => 'active',
        ]);

        // status=active still includes products that were never published to
        // the Online Store sales channel (published_at stays null) - those
        // don't appear on the storefront either, so they'd inflate the count
        // and get suggested for products a customer can't actually go buy.
        $products = collect($response->json('products', []))
            ->filter(fn ($product) => !empty($product['published_at']))
            ->values()
            ->all();
        $syncedProductIds = [];

        foreach ($products as $product) {
            $syncedProductIds[] = 'gid://shopify/Product/' . $product['id'];
            $price = $product['variants'][0]['price'] ?? null;
            $compareAtPrice = $product['variants'][0]['compare_at_price'] ?? null;
            $tags = $product['tags'] ?? '';
            $type = $product['product_type'] ?? '';
            $handle = $product['handle'] ?? '';
            $variants = $product['variants'] ?? [];
            $imageUrl = $product['image']['src'] ?? null;

            // Shopify's fully native gift cards live on a separate Admin
            // resource (/gift_cards.json, needs read_gift_cards scope, which
            // isn't granted here). A gift card sold as a regular product -
            // the common setup for small merchants - is reliably identified
            // by its variant's fulfillment_service being "gift_card"
            // (product_type is merchant-editable free text and inconsistent,
            // e.g. "giftcard" with no space, so it's only a fallback signal).
            $isGiftCard = collect($variants)->contains(fn ($v) => ($v['fulfillment_service'] ?? '') === 'gift_card')
                || str_contains(strtolower(str_replace(' ', '', $type)), 'giftcard')
                || str_contains(strtolower(str_replace(' ', '', $tags)), 'giftcard');

            if (count($variants) > 1) {
                $availability = collect($variants)->map(function ($v) {
                    $label = $v['option1'] ?? $v['title'];
                    $stock = ($v['inventory_quantity'] ?? 0) > 0 ? 'in stock' : 'out of stock';
                    return "{$label} ({$stock})";
                })->implode(', ');
            } else {
                $availability = (($variants[0]['inventory_quantity'] ?? 0) > 0) ? 'In stock' : 'Out of stock';
            }

            $isOnSale = $compareAtPrice && $price && (float) $compareAtPrice > (float) $price;
            $saleText = $isOnSale
                ? '. On sale: was ' . ChatAnswerResolver::formatMoney($compareAtPrice, $currency)
                    . ', now ' . ChatAnswerResolver::formatMoney($price, $currency)
                : '';

            $content = trim($product['title'] . '. ' . $type . '. ' . $tags
                . ($price ? '. Price: ' . ChatAnswerResolver::formatMoney($price, $currency) : '')
                . '. Availability: ' . $availability
                . $saleText);

            $this->upsertKnowledge(
                'gid://shopify/Product/' . $product['id'],
                'product',
                $content,
                $product['title'],
                $price,
                'https://' . $this->shop . '/products/' . $handle,
                $isOnSale ? $compareAtPrice : null,
                $imageUrl,
                $isGiftCard
            );
        }

        // upsertKnowledge() only ever inserts/updates - a product that was
        // deleted, or that fell out of the active/published set since the
        // last sync (e.g. archived), would otherwise stay in knowledge_base
        // forever and keep getting counted/matched even though it's no
        // longer real.
        $this->pruneRemovedProducts($syncedProductIds);
    }

    private function pruneRemovedProducts(array $syncedProductIds): void
    {
        $query = DB::connection('pgsql_rag')->table('knowledge_base')
            ->where('shop_id', $this->shop)
            ->where('source_type', 'product');

        if (!empty($syncedProductIds)) {
            $query->whereNotIn('product_id', $syncedProductIds);
        }

        $query->delete();
    }

    private function syncPolicies(string $token): void
    {
        $response = Http::withHeaders([
            'X-Shopify-Access-Token' => $token,
        ])->get("https://{$this->shop}/admin/api/2026-01/policies.json");

        $policies = $response->json('policies', []);

        foreach ($policies as $policy) {
            $body = strip_tags($policy['body'] ?? '');
            $content = trim($policy['title'] . ': ' . $body);

            if (!$content) {
                continue;
            }

            $this->upsertKnowledge(
                'policy-' . $policy['handle'],
                'faq',
                mb_substr($content, 0, 2000)
            );
        }
    }

    private function upsertKnowledge(
        string $productId,
        string $sourceType,
        string $content,
        ?string $title = null,
        ?string $price = null,
        ?string $url = null,
        ?string $compareAtPrice = null,
        ?string $imageUrl = null,
        bool $isGiftCard = false
    ): void {
        $ollamaUrl = env('OLLAMA_URL', 'http://localhost:11434');

        $embedResponse = Http::post($ollamaUrl . '/api/embed', [
            'model' => 'nomic-embed-text',
            'input' => $content,
            'keep_alive' => -1,
        ]);

        $vector = $embedResponse->json('embeddings.0');

        if (!$vector) {
            return;
        }

        $vectorLiteral = '[' . implode(',', $vector) . ']';

        DB::connection('pgsql_rag')->statement(
            'INSERT INTO knowledge_base (shop_id, product_id, source_type, content, embedding, title, price, url, compare_at_price, image_url, is_gift_card, updated_at)
             VALUES (?, ?, ?, ?, ?::vector, ?, ?, ?, ?, ?, ?, now())
             ON CONFLICT (shop_id, product_id)
             DO UPDATE SET content = excluded.content, embedding = excluded.embedding,
                            title = excluded.title, price = excluded.price, url = excluded.url,
                            compare_at_price = excluded.compare_at_price, image_url = excluded.image_url,
                            is_gift_card = excluded.is_gift_card,
                            updated_at = now()',
            [
                $this->shop, $productId, $sourceType, $content, $vectorLiteral,
                $title, $price, $url, $compareAtPrice, $imageUrl,
                $isGiftCard ? 'true' : 'false',
            ]
        );
    }
}
