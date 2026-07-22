<?php

namespace App\Services;

use App\Models\WidgetSettings;
use Illuminate\Support\Facades\DB;

class ChatAnswerResolver
{
    public function __construct(private OrderLookupService $orderLookup)
    {
    }

    /**
     * Try to answer instantly without touching the LLM. Returns null when the
     * question genuinely needs semantic retrieval + generation.
     */
    public function resolve(string $shop, string $question, array $history): ?array
    {
        $isRomanUrdu = $this->looksLikeRomanUrdu($question);

        // Match the exact question phrases we ask, not just "order number" as
        // a loose substring - the final "not found" message also contains
        // that phrase ("double-check your order number and email"), which
        // would otherwise wrongly re-trigger the order flow forever after
        // every lookup, found or not.
        $lastBotMessage = collect($history)->where('role', 'bot')->last()['text'] ?? '';
        $awaitingOrderInfo = str_contains($lastBotMessage, 'so I can look that up for you?')
            || str_contains($lastBotMessage, 'email address used at checkout for that order')
            || str_contains($lastBotMessage, 'order number bata dein')
            || str_contains($lastBotMessage, 'email bhi chahiye jo checkout');

        // Only keep treating this as "still answering the order-status
        // question" if the reply actually looks like one (a number, an
        // email) or doesn't clearly belong to some other request - otherwise
        // a customer moving on to a completely different question (e.g.
        // tapping the "cheapest items" quick reply) gets trapped forever
        // re-asking for an order number.
        if ($awaitingOrderInfo && $this->looksLikeOrderReply($question)) {
            return $this->resolveOrderStatus($shop, $question, $history, $isRomanUrdu);
        }

        if ($this->isOrderStatusIntent($question)) {
            return $this->resolveOrderStatus($shop, $question, $history, $isRomanUrdu);
        }

        if ($this->isRandomProductIntent($question)) {
            return $this->resolveRandomProduct($shop, $isRomanUrdu);
        }

        // No real sales data is synced anywhere in this app, so "what's your
        // best seller" can never be answered honestly by retrieval or the
        // LLM - asking the model to just not invent one (a prompt rule) isn't
        // reliable enough on its own with a small local model, so this needs
        // the same guaranteed, deterministic answer as order status/count.
        if ($this->isBestSellerIntent($question)) {
            $answer = $isRomanUrdu
                ? "Mere paas real sales data nahi hai is liye main confidently nahi keh sakta konsa item sab se zyada bikta hai. Price, category, ya features ke hisaab se madad kar sakta hoon - kya dhoond rahe hain?"
                : "I don't have real sales data, so I can't say for sure what's best-selling. I can help you pick based on price, category, or features instead - what are you looking for?";

            return ['answer' => $answer, 'products' => []];
        }

        // "How many products do you have" contains both a product word and a
        // browse word ("have"), which would otherwise also match
        // isBrowseIntent() below - count questions need the real count woven
        // into a sentence by the LLM, so defer to that path instead of
        // answering with the gift-card/cheapest-items list.
        if ($this->isCountIntent($question)) {
            return null;
        }

        // An explicit "list ALL items/products" request wants the real full
        // catalog, not the curated gift-card + cheapest-items teaser that a
        // vague "what do you have?" gets - check this before isBrowseIntent().
        if ($this->isFullListIntent($question)) {
            return $this->resolveFullList($shop, $isRomanUrdu);
        }

        if ($this->isBrowseIntent($question)) {
            return $this->resolveBrowse($shop, $isRomanUrdu);
        }

        return null;
    }

    private function resolveOrderStatus(string $shop, string $question, array $history, bool $isRomanUrdu): array
    {
        // Check each of the customer's own messages individually (most recent
        // first), not one giant concatenated blob - a bare order number given
        // a turn or two ago (e.g. just "7863") only matches because it's on
        // its own line; gluing it into a long blob with unrelated words
        // between it and "order" breaks the context-based regex below and
        // makes the bot "forget" a number/email it was already given.
        $recentUserTexts = collect($history)->where('role', 'user')->pluck('text')->push($question)->reverse();

        $orderNumber = null;
        $email = null;

        foreach ($recentUserTexts as $text) {
            $orderNumber = $orderNumber ?? $this->extractOrderNumber($text);
            $email = $email ?? $this->extractEmail($text);
        }

        if (!$orderNumber) {
            $answer = $isRomanUrdu
                ? 'Zaroor - apna order number bata dein taake main check kar sakoon.'
                : 'Sure - can you share your order number so I can look that up for you?';
        } elseif (!$email) {
            // Repeating the identical "we need your email" sentence forever,
            // with no acknowledgment of what was actually typed, reads as a
            // broken loop to a customer who did attempt an email but typo'd
            // it (missing dot, no real domain) - give them an actionable
            // reason instead of the same generic prompt again.
            $looksLikeAttemptedEmail = str_contains($question, '@');

            if ($looksLikeAttemptedEmail) {
                $answer = $isRomanUrdu
                    ? 'Yeh email sahi format mein nahi lag raha - zara dobara check karke bhejein (jaise: name@example.com).'
                    : "That doesn't look like a valid email address - could you double-check it and send it again? (e.g. name@example.com)";
            } else {
                $answer = $isRomanUrdu
                    ? 'Privacy ke liye mujhe wo email bhi chahiye jo checkout par use hui thi.'
                    : 'To protect your privacy, I also need the email address used at checkout for that order.';
            }
        } else {
            // Never trust a logged-in customer id here - this path (chat) is not
            // signature-verified like the dedicated order-status endpoint, so we
            // always require the explicit order number + email match.
            $answer = $this->orderLookup->lookup($shop, null, $orderNumber, $email);
        }

        return ['answer' => $answer, 'products' => []];
    }

    private function resolveRandomProduct(string $shop, bool $isRomanUrdu): array
    {
        $pick = DB::connection('pgsql_rag')->selectOne(
            "SELECT title, price, url, image_url FROM knowledge_base
             WHERE shop_id = ? AND source_type = 'product' AND is_gift_card = false AND title IS NOT NULL
             ORDER BY random() LIMIT 1",
            [$shop]
        );

        if (!$pick) {
            $answer = $isRomanUrdu
                ? 'Abhi suggest karne ke liye koi product nahi hai. Kisi aur cheez mein madad chahiye?'
                : "I don't have any products to suggest right now. Would you like help with something else?";

            return ['answer' => $answer, 'products' => []];
        }

        $priceLabel = self::formatMoney($pick->price, $this->currencyFor($shop));

        $answer = $isRomanUrdu
            ? "Ye kaisa raha - {$pick->title}? Sirf {$priceLabel} mein."
            : "How about the {$pick->title}? It's {$priceLabel}.";

        return [
            'answer' => $answer,
            'products' => [[
                'title' => $pick->title,
                'price' => $priceLabel,
                'url' => $pick->url,
                'image_url' => $pick->image_url,
            ]],
        ];
    }

    private function resolveBrowse(string $shop, bool $isRomanUrdu): ?array
    {
        $giftCard = DB::connection('pgsql_rag')->selectOne(
            "SELECT title, price, url, image_url FROM knowledge_base
             WHERE shop_id = ? AND source_type = 'product' AND is_gift_card = true LIMIT 1",
            [$shop]
        );

        $cheapest = DB::connection('pgsql_rag')->select(
            "SELECT title, price, url, image_url FROM knowledge_base
             WHERE shop_id = ? AND source_type = 'product' AND is_gift_card = false AND price IS NOT NULL
             ORDER BY price ASC LIMIT 3",
            [$shop]
        );

        if (!$giftCard && empty($cheapest)) {
            return null;
        }

        $currency = $this->currencyFor($shop);
        $products = [];
        $lines = [];

        if ($giftCard) {
            $priceLabel = self::formatMoney($giftCard->price, $currency);
            $products[] = ['title' => $giftCard->title, 'price' => $priceLabel, 'url' => $giftCard->url, 'image_url' => $giftCard->image_url];
            $lines[] = '🎁 ' . $giftCard->title . ' — ' . $priceLabel;
        }

        foreach ($cheapest as $index => $item) {
            $priceLabel = self::formatMoney($item->price, $currency);
            $products[] = ['title' => $item->title, 'price' => $priceLabel, 'url' => $item->url, 'image_url' => $item->image_url];
            $lines[] = ($index + 1) . '. ' . $item->title . ' — ' . $priceLabel;
        }

        $intro = $isRomanUrdu
            ? 'Yeh do options hain jo aapko pasand aa sakte hain:'
            : 'Here are a couple of great options for you:';

        return [
            'answer' => $intro . "\n\n" . implode("\n", $lines),
            'products' => $products,
        ];
    }

    private function currencyFor(string $shop): string
    {
        return WidgetSettings::where('shop', $shop)->value('currency') ?? 'USD';
    }

    /**
     * A merchant's real catalog page exists for a reason - a chat bubble is
     * not the place to reproduce a 1000-product storefront. Small stores get
     * a genuine full list; anything larger gets an honest small sample, an
     * invitation to narrow down, and a link to the real catalog instead.
     */
    private const FULL_LIST_THRESHOLD = 12;

    private function resolveFullList(string $shop, bool $isRomanUrdu): ?array
    {
        $totalCount = (int) DB::connection('pgsql_rag')->selectOne(
            "SELECT count(*) as total FROM knowledge_base WHERE shop_id = ? AND source_type = 'product'",
            [$shop]
        )->total;

        if ($totalCount === 0) {
            return null;
        }

        if ($totalCount > self::FULL_LIST_THRESHOLD) {
            return $this->resolveLargeCatalogSample($shop, $isRomanUrdu, $totalCount);
        }

        $products = DB::connection('pgsql_rag')->select(
            "SELECT title, price, url, image_url FROM knowledge_base
             WHERE shop_id = ? AND source_type = 'product' ORDER BY title ASC",
            [$shop]
        );

        $currency = $this->currencyFor($shop);
        $cards = [];
        $lines = [];

        foreach ($products as $index => $item) {
            $priceLabel = self::formatMoney($item->price, $currency);
            $cards[] = ['title' => $item->title, 'price' => $priceLabel, 'url' => $item->url, 'image_url' => $item->image_url];
            $lines[] = ($index + 1) . '. ' . $item->title . ' — ' . $priceLabel;
        }

        $intro = $isRomanUrdu
            ? 'Yeh hain hamari store ke tamam items:'
            : 'Here is the full list of items in our store:';

        return [
            'answer' => $intro . "\n\n" . implode("\n", $lines),
            'products' => $cards,
        ];
    }

    private function resolveLargeCatalogSample(string $shop, bool $isRomanUrdu, int $totalCount): array
    {
        $giftCard = DB::connection('pgsql_rag')->selectOne(
            "SELECT title, price, url, image_url FROM knowledge_base
             WHERE shop_id = ? AND source_type = 'product' AND is_gift_card = true LIMIT 1",
            [$shop]
        );

        $sample = DB::connection('pgsql_rag')->select(
            "SELECT title, price, url, image_url FROM knowledge_base
             WHERE shop_id = ? AND source_type = 'product' AND is_gift_card = false AND price IS NOT NULL
             ORDER BY price ASC LIMIT 3",
            [$shop]
        );

        $currency = $this->currencyFor($shop);
        $cards = [];
        $lines = [];

        if ($giftCard) {
            $priceLabel = self::formatMoney($giftCard->price, $currency);
            $cards[] = ['title' => $giftCard->title, 'price' => $priceLabel, 'url' => $giftCard->url, 'image_url' => $giftCard->image_url];
            $lines[] = '🎁 ' . $giftCard->title . ' — ' . $priceLabel;
        }

        foreach ($sample as $index => $item) {
            $priceLabel = self::formatMoney($item->price, $currency);
            $cards[] = ['title' => $item->title, 'price' => $priceLabel, 'url' => $item->url, 'image_url' => $item->image_url];
            $lines[] = ($index + 1) . '. ' . $item->title . ' — ' . $priceLabel;
        }

        // Never claim a product is a "best seller" or "top pick" - we have no
        // real sales data synced, so that would be an invented claim (rule 7
        // in the LLM prompt bans exactly this; keep the same standard here).
        $catalogUrl = 'https://' . $shop . '/collections/all';

        $answer = $isRomanUrdu
            ? "Hamari store mein {$totalCount} items hain, is liye poori list yahan dikhana mumkin nahi - chand items:\n\n"
                . implode("\n", $lines)
                . "\n\nMujhe bata dein kis category ya budget ki cheez chahiye, ya poora catalog yahan dekhein: {$catalogUrl}"
            : "We have {$totalCount} products, so here's a small sample rather than the full list:\n\n"
                . implode("\n", $lines)
                . "\n\nTell me what category or budget you're looking for and I can narrow it down, or browse the full catalog here: {$catalogUrl}";

        return ['answer' => $answer, 'products' => $cards];
    }

    public static function formatMoney(?string $amount, ?string $currencyCode = null): string
    {
        if ($amount === null || $amount === '') {
            return '';
        }

        $code = strtoupper($currencyCode ?: 'USD');
        $value = (float) $amount;

        if (class_exists(\NumberFormatter::class)) {
            $formatter = new \NumberFormatter('en', \NumberFormatter::CURRENCY);
            $formatted = $formatter->formatCurrency($value, $code);

            if ($formatted !== false) {
                return $formatted;
            }
        }

        return number_format($value, 2) . ' ' . $code;
    }

    public function isOrderStatusIntent(string $question): bool
    {
        if (preg_match('/\b(track(ing)? my order|where is my order|order status|my order)\b/i', $question)) {
            return true;
        }

        // Roman Urdu: "mera order kidhar pahuncha", "order kahan hai", etc.
        if (preg_match('/\border\b.{0,20}\b(kidhar|kahan|kab|pahunch\w*|pohonch\w*)\b/i', $question)
            || preg_match('/\b(kidhar|kahan|kab|pahunch\w*|pohonch\w*)\b.{0,20}\border\b/i', $question)) {
            return true;
        }

        $hasOrderWord = $this->fuzzyContains($question, ['order', 'shipment', 'delivery'], 1);
        $hasStatusWord = $this->fuzzyContains($question, ['track', 'status', 'where', 'shipped', 'arrive', 'kidhar', 'kahan', 'pahuncha', 'pohoncha'], 2);

        return $hasOrderWord && $hasStatusWord;
    }

    public function isBrowseIntent(string $question): bool
    {
        // A generic "gift cards?" or "what's available" match is only a real
        // browse request when it's the whole ask - a longer message tacking
        // specific conditions onto one of those phrases (size, color, a
        // shipping guarantee) needs the LLM's rules (stock/shipping checks),
        // not the canned list, so it must fall through instead of matching
        // here. Same guard already used by isRandomProductIntent() below.
        if (str_word_count($question) > 6) {
            return false;
        }

        if (preg_match('/\b(what (do you|products do you) (have|sell|offer)|show me (your |the )?products|what.?s available|gift cards?)\b/i', $question)) {
            return true;
        }

        // Roman Urdu: "kon kon si chezein hain", "kya kya hai", "aapke pass kaunsi cheezein hain"
        if (preg_match('/\b(kon\s?kon\s?si|kya\s?kya|kaunsi)\s?(chez|chize|cheez)\w*/i', $question)) {
            return true;
        }

        $hasProductWord = $this->fuzzyContains($question, ['products', 'items', 'chezein', 'cheezein', 'chizain'], 2);
        $hasBrowseWord = $this->fuzzyContains($question, ['have', 'sell', 'dikhao', 'dhoondna', 'dhundna', 'chahiye'], 2);

        return $hasProductWord && $hasBrowseWord;
    }

    public function isFullListIntent(string $question): bool
    {
        if (preg_match('/\b(all (the )?(items|products)|list (of )?(all )?(the )?(items|products|categories)|full (list|catalog)|entire (catalog|store|inventory)|everything you (have|sell)|show me everything)\b/i', $question)) {
            return true;
        }

        // Roman Urdu: "tamam products", "sari cheezein", "sab kuch dikhao"
        if (preg_match('/\b(tamam|sari|sab)\s?(products?|chez\w*|cheez\w*|kuch)\b/i', $question)) {
            return true;
        }

        return false;
    }

    public function isCountIntent(string $question): bool
    {
        if (preg_match('/\b(how many (products|items)|total (products|items|number)|number of (products|items))\b/i', $question)) {
            return true;
        }

        $hasQuantityWord = $this->fuzzyContains($question, ['many', 'total', 'number'], 1);
        $hasProductWord = $this->fuzzyContains($question, ['products', 'product', 'items', 'item'], 2);

        return $hasQuantityWord && $hasProductWord;
    }

    public function isHumanHandoffIntent(string $question): bool
    {
        if (preg_match('/\b(human agent|customer service (agent|rep)|live agent|live chat with)\b/i', $question)) {
            return true;
        }

        // Deliberately not adjacency-based ("talk to a human") - real
        // phrasing varies too much in word order ("is there a human I can
        // talk to", "can I speak with a real person") to pin down with a
        // rigid phrase match. Requiring a connecting verb AND a
        // person/agent word to BOTH appear anywhere in the message is more
        // robust to word order, while still not matching a bare mention of
        // "human"/"person" on its own (e.g. "are you a real person or a
        // bot?" - a question about the AI itself, rule 20, not a transfer
        // request - has a target word but no connecting verb).
        $hasConnectWord = (bool) preg_match('/\b(speak|talk|chat|connect|transfer)\b/i', $question);
        $hasTargetWord = (bool) preg_match('/\b(human|agent|person|someone|rep|representative)\b/i', $question);

        return $hasConnectWord && $hasTargetWord;
    }

    public function isComplaintIntent(string $question): bool
    {
        if (preg_match('/\b(i want to (file a |make a |lodge a )?complain(t)?|i have a complaint|make a complaint|lodge a complaint|this is (unacceptable|ridiculous))\b/i', $question)) {
            return true;
        }

        return $this->fuzzyContains($question, ['complain', 'complaint'], 2);
    }

    public function isBestSellerIntent(string $question): bool
    {
        // Covers both "what's your best-selling product" and the bare
        // "which is the best product" phrasing - both are really asking the
        // same ungrounded "what's popular/recommended" question, not asking
        // about one specific already-named product's qualities.
        if (preg_match('/\b(best.?sell(ing|er)?|most popular|top seller|top pick|trending|most bought|customer favorite|(best|top|greatest) (product|item)s?( (do|does) you have)?)\b/i', $question)) {
            return true;
        }

        // Only trust the fuzzy/typo-tolerant match on short, simple messages
        // - same guard used by isRandomProductIntent()/isBrowseIntent()
        // below. Without it, an ordinary word in a longer sentence can land
        // within the edit-distance tolerance of a target by pure
        // coincidence (e.g. "sending" is only 2 edits from "trending"),
        // despite having nothing to do with what's popular or trending.
        if (str_word_count($question) > 6) {
            return false;
        }

        return $this->fuzzyContains($question, ['bestseller', 'popular', 'trending'], 2);
    }

    public function isRandomProductIntent(string $question): bool
    {
        if (preg_match('/\b(random product|surprise me|pick (one|something) for me|any recommendation)\b/i', $question)) {
            return true;
        }

        // Only trust the fuzzy/typo-tolerant match on short, simple messages -
        // a longer multi-part request that happens to contain a typo'd
        // "random" (e.g. "choose 7 random products and calculate the
        // discount") is not a simple "surprise me" ask and needs the LLM to
        // handle the rest of the request, not a single deterministic pick.
        if (str_word_count($question) > 6) {
            return false;
        }

        return $this->fuzzyContains($question, ['random', 'surprise'], 2);
    }

    public function isCheapestIntent(string $question): bool
    {
        if (preg_match('/\b(cheapest|lowest price|lowest cost|least expensive|most affordable)\b/i', $question)) {
            return true;
        }

        // Roman Urdu: "sasta chahiye", "mera budget kam hai"
        if (preg_match('/\b(sasta|sasti|kam\s?budget|budget\s?kam)\b/i', $question)) {
            return true;
        }

        return $this->fuzzyContains($question, ['cheapest', 'cheap', 'lowest', 'affordable', 'sasta', 'sasti'], 2);
    }

    public function isSaleIntent(string $question): bool
    {
        if (preg_match('/\b(on sale|discount(ed)?|deal|clearance|reduced|special offer)\b/i', $question)) {
            return true;
        }

        return $this->fuzzyContains($question, ['sale', 'discount', 'deal', 'clearance', 'offer'], 2);
    }

    /**
     * Find the specific product the bot last talked about, by looking for its
     * exact title inside its own last message. Follow-up questions like "if I
     * buy 7 of this, do I get a discount" don't name the product themselves,
     * so retrieval (fuzzy title match or vector search) can drift onto a
     * different, similarly-priced item - this guarantees the actual product
     * being discussed is always available in context for the LLM to use.
     */
    public function findRecentlyDiscussedProduct(string $shop, array $history): ?object
    {
        $lastBotMessage = collect($history)->where('role', 'bot')->last()['text'] ?? '';

        if (!$lastBotMessage) {
            return null;
        }

        $products = DB::connection('pgsql_rag')->select(
            "SELECT content, title, price, url, source_type FROM knowledge_base
             WHERE shop_id = ? AND source_type = 'product' AND title IS NOT NULL",
            [$shop]
        );

        foreach ($products as $product) {
            if (stripos($lastBotMessage, $product->title) !== false) {
                return $product;
            }
        }

        return null;
    }

    public function extractBudget(string $question, ?string $currencyCode = null): ?float
    {
        // "my budget is 800" has no currency symbol at all - if "budget" is
        // right next to a number, that alone is enough, no $ or "dollars" needed.
        if (preg_match('/budget\D{0,15}(\d+(\.\d+)?)/i', $question, $matches)) {
            return (float) $matches[1];
        }

        $currencyPattern = $currencyCode ? preg_quote($currencyCode, '/') : null;

        $matchedAmount = preg_match('/\$\s?(\d+(\.\d+)?)/', $question, $matches)
            || preg_match('/(\d+(\.\d+)?)\s?\$/', $question, $matches)
            || preg_match('/(\d+(\.\d+)?)\s?(dollars?|bucks?)/i', $question, $matches)
            || preg_match('/(\d+(\.\d+)?)\s?(rupees?|rs\.?|pkr)/i', $question, $matches)
            || ($currencyPattern && preg_match('/(\d+(\.\d+)?)\s?' . $currencyPattern . '/i', $question, $matches));

        if (!$matchedAmount) {
            return null;
        }

        $hasLimitWord = preg_match(
            '/\b(under|below|less than|cheaper than|budget|max|maximum|up to|within|range|tak|andar)\b/i',
            $question
        ) || $this->fuzzyContains($question, ['budget', 'under', 'below', 'max', 'maximum', 'range'], 2);

        return $hasLimitWord ? (float) $matches[1] : null;
    }

    public function containsProfanity(string $question): bool
    {
        $profanity = ['fuck', 'fck', 'fuk', 'shit', 'sht', 'bitch', 'asshole', 'bastard', 'damn it', 'piss off'];
        $clean = strtolower(preg_replace('/[^a-z\s]/i', '', $question));

        foreach ($profanity as $word) {
            if (str_contains($clean, $word)) {
                return true;
            }
        }

        return false;
    }

    public function isNonProductAnswer(string $answer): bool
    {
        $phrases = [
            "couldn't find any", 'could not find any', 'not sure i understand',
            'please rephrase', 'looks like a typo', 'accidentally typed',
            'random keystrokes',
        ];

        $clean = strtolower($answer);

        foreach ($phrases as $phrase) {
            if (str_contains($clean, $phrase)) {
                return true;
            }
        }

        return false;
    }

    public function findTitleMatches(string $shop, string $question): array
    {
        $products = DB::connection('pgsql_rag')->select(
            "SELECT content, title, price, url, source_type FROM knowledge_base
             WHERE shop_id = ? AND source_type = 'product' AND title IS NOT NULL",
            [$shop]
        );

        $stopwords = ['the', 'a', 'an', 'of', 'and', 'with', 'at', 'snowboard'];
        $questionWords = preg_split('/\s+/', strtolower(preg_replace('/[^a-z0-9\s]/i', '', $question)));

        $matched = [];

        foreach ($products as $product) {
            $titleWords = preg_split('/\s+/', strtolower(preg_replace('/[^a-z0-9\s]/i', '', $product->title)));
            $distinctiveWords = array_filter($titleWords, fn ($w) => strlen($w) >= 3 && !in_array($w, $stopwords, true));

            foreach ($distinctiveWords as $titleWord) {
                foreach ($questionWords as $questionWord) {
                    if ($questionWord !== '' && levenshtein($titleWord, $questionWord) <= 1) {
                        $matched[] = $product;
                        continue 3;
                    }
                }
            }
        }

        return $matched;
    }

    /**
     * Category/keyword search, unlike findTitleMatches() above - this is for
     * "I want a snowboard" style browsing, not a specific product name, so it
     * deliberately does NOT stopword category words like "snowboard" and uses
     * a plain ILIKE rather than fuzzy per-word matching.
     */
    public function searchProductsByKeyword(string $shop, string $question, int $limit = 5): array
    {
        $words = $this->extractCategoryKeywords($question);

        if (empty($words)) {
            return [];
        }

        $matched = [];

        foreach ($words as $word) {
            if (count($matched) >= $limit) {
                break;
            }

            $rows = DB::connection('pgsql_rag')->select(
                "SELECT content, title, price, url, source_type FROM knowledge_base
                 WHERE shop_id = ? AND source_type = 'product' AND title IS NOT NULL AND title ILIKE ?
                 LIMIT ?",
                [$shop, '%' . $word . '%', $limit]
            );

            foreach ($rows as $row) {
                if (!isset($matched[$row->title]) && count($matched) < $limit) {
                    $matched[$row->title] = $row;
                }
            }
        }

        return array_values($matched);
    }

    /**
     * Shared tokenizer behind searchProductsByKeyword() and the category
     * count check below - deliberately does NOT stopword category words like
     * "snowboard" the way findTitleMatches() does, since here that word IS
     * the thing we're trying to find/count.
     */
    private function extractCategoryKeywords(string $question): array
    {
        $stopwords = ['the', 'a', 'an', 'of', 'and', 'with', 'at', 'for', 'some', 'any', 'want', 'need', 'looking', 'buy', 'get', 'show', 'me', 'you', 'have', 'has', 'that', 'this', 'how', 'many', 'much', 'total', 'number', 'give'];

        return array_values(array_filter(
            preg_split('/\s+/', strtolower(preg_replace('/[^a-z0-9\s]/i', '', $question))),
            fn ($w) => strlen($w) >= 3 && !in_array($w, $stopwords, true)
        ));
    }

    /**
     * "How many snowboard(s) total" - unlike isCountIntent() below (which
     * only fires for the literal words "products"/"items", scoped to the
     * WHOLE catalog), this fires for a quantity word next to a category term
     * and is meant to be grounded with a real per-category COUNT(*), not the
     * capped handful of rows the LLM's retrieval context happens to contain.
     */
    public function isCategoryCountIntent(string $question): bool
    {
        $hasQuantityWord = $this->fuzzyContains($question, ['many', 'total', 'number'], 1);

        if (!$hasQuantityWord) {
            return false;
        }

        // "how many products/items" is the existing isCountIntent() case
        // (whole-catalog count) - don't double-handle it here.
        if (preg_match('/\b(products?|items?)\b/i', $question)) {
            return false;
        }

        return !empty($this->extractCategoryKeywords($question));
    }

    public function countProductsByKeyword(string $shop, string $question): ?array
    {
        $words = $this->extractCategoryKeywords($question);

        if (empty($words)) {
            return null;
        }

        $keyword = $words[0];

        $count = DB::connection('pgsql_rag')->selectOne(
            "SELECT count(*) as total FROM knowledge_base
             WHERE shop_id = ? AND source_type = 'product' AND title ILIKE ?",
            [$shop, '%' . $keyword . '%']
        )->total;

        return ['keyword' => $keyword, 'count' => (int) $count];
    }

    public function formatBusinessHours(?WidgetSettings $settings): ?string
    {
        if (!$settings || !$settings->business_hours) {
            return null;
        }

        $days = ['monday' => 'Mon', 'tuesday' => 'Tue', 'wednesday' => 'Wed', 'thursday' => 'Thu', 'friday' => 'Fri', 'saturday' => 'Sat', 'sunday' => 'Sun'];

        return collect($days)->map(function ($label, $key) use ($settings) {
            $day = $settings->business_hours[$key] ?? null;

            if (!$day || ($day['closed'] ?? false)) {
                return "{$label}: Closed";
            }

            return "{$label}: {$day['open']}-{$day['close']}";
        })->implode(', ');
    }

    private function extractOrderNumber(string $text): ?string
    {
        $trimmed = trim($text);

        // A bare number on its own (e.g. "7863") is the number - this is how
        // most customers actually reply when asked for their order number.
        if (preg_match('/^\d{3,7}$/', $trimmed)) {
            return $trimmed;
        }

        if (preg_match('/#\s?(\d{3,7})/', $text, $matches)) {
            return $matches[1];
        }

        if (preg_match('/order\s*(?:number|no\.?|#)?\s*:?\s*(\d{3,7})/i', $text, $matches)) {
            return $matches[1];
        }

        return null;
    }

    private function extractEmail(string $text): ?string
    {
        if (preg_match('/[\w.+-]+@[\w-]+\.[a-zA-Z]{2,}/', $text, $matches)) {
            return $matches[0];
        }

        return null;
    }

    private function looksLikeOrderReply(string $question): bool
    {
        if (preg_match('/\d{3,7}/', $question) || preg_match('/[\w.+-]+@[\w-]+\.[a-zA-Z]{2,}/', $question)) {
            return true;
        }

        // No number or email in it - only keep waiting for one if this
        // doesn't already look like some other well-defined request the
        // customer has clearly moved on to.
        return !$this->isBrowseIntent($question)
            && !$this->isRandomProductIntent($question)
            && !$this->isCheapestIntent($question)
            && !$this->isSaleIntent($question)
            && !$this->isCountIntent($question);
    }

    private function looksLikeRomanUrdu(string $text): bool
    {
        $markers = ['hai', 'mera', 'meri', 'kidhar', 'kahan', 'chahiye', 'chahta', 'chahti', 'kya', 'kon', 'sasta', 'sasti', 'dikhao', 'dhoondna', 'dhundna', 'pahuncha', 'pohoncha', 'chezein', 'cheezein', 'chizain'];
        $clean = strtolower(preg_replace('/[^a-z\s]/i', '', $text));
        $words = preg_split('/\s+/', trim($clean));

        foreach ($words as $word) {
            if (in_array($word, $markers, true)) {
                return true;
            }
        }

        return false;
    }

    private function fuzzyContains(string $question, array $targets, int $maxDistance = 2): bool
    {
        $clean = preg_replace('/[^a-z0-9\s]/', '', strtolower($question));
        $words = preg_split('/\s+/', trim($clean));

        foreach ($words as $word) {
            if (strlen($word) < 4) {
                continue;
            }
            foreach ($targets as $target) {
                // Scale the allowed edit distance down for short target words -
                // a distance of 2 on a 4-letter word like "sale" covers half the
                // word, causing common unrelated words ("have", "tell") to match.
                $effectiveMax = min($maxDistance, max(1, intdiv(strlen($target), 3)));

                if (levenshtein($word, $target) <= $effectiveMax) {
                    return true;
                }
            }
        }

        return false;
    }
}
