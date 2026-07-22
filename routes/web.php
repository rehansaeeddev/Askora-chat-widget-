<?php


use App\Http\Controllers\AnalyticsController;
use App\Http\Controllers\ChatWidgetController;
use App\Http\Controllers\ConversationController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\WidgetSettingsController;
use Illuminate\Support\Facades\Route;
use App\Jobs\SyncProductsJob;
use App\Models\WidgetSettings;
use Shopify\Auth\OAuth;
use Shopify\Context;
use Shopify\Utils;


Route::get('/', [WidgetSettingsController::class, 'dashboard']);
Route::get('/settings', [WidgetSettingsController::class, 'index']);
Route::post('/settings', [WidgetSettingsController::class, 'update']);
Route::get('/analytics', [AnalyticsController::class, 'index']);
Route::get('/manual', [WidgetSettingsController::class, 'manual']);
Route::get('/conversations', [ConversationController::class, 'index']);


Route::get('/apps/chat-widget/config', [ChatWidgetController::class, 'config']);
Route::post('/apps/chat-widget/track', [ChatWidgetController::class, 'track']);
Route::post('/apps/chat-widget/ask', [ChatWidgetController::class, 'ask']);
Route::get('/apps/chat-widget/ask/status', [ChatWidgetController::class, 'askStatus']);
Route::post('/apps/chat-widget/handoff/request', [ChatWidgetController::class, 'requestHandoff']);
Route::get('/apps/chat-widget/conversation/status', [ChatWidgetController::class, 'conversationStatus']);
Route::post('/apps/chat-widget/feedback', [ChatWidgetController::class, 'feedback']);
Route::post('/apps/chat-widget/order-status', [OrderController::class, 'status'])
    ->middleware(['verify.shopify.proxy', 'throttle:5,1']);

Route::get('/apps/admin/conversations', [ConversationController::class, 'list']);
Route::get('/apps/admin/conversations/{sessionToken}/messages', [ConversationController::class, 'messages']);
Route::post('/apps/admin/conversations/{sessionToken}/reply', [ConversationController::class, 'reply']);
Route::post('/apps/admin/conversations/{sessionToken}/close', [ConversationController::class, 'close']);
Route::post('/apps/admin/conversations/{sessionToken}/suggest', [ConversationController::class, 'generateSuggestion']);
Route::get('/apps/admin/conversations/{sessionToken}/suggest', [ConversationController::class, 'suggestion']);




Route::get('/auth', function (\Illuminate\Http\Request $request) {
    $shop = Utils::sanitizeShopDomain($request->query('shop', ''));

    if (!$shop) {
        return response('Missing shop parameter.', 400);
    }

    $authUrl = OAuth::begin($shop, '/auth/callback', false);

    return redirect($authUrl);
});

Route::get('/auth/callback', function (\Illuminate\Http\Request $request) {
    $session = OAuth::callback(
        $request->cookies->all(),
        $request->query->all(),
    );

    $host = $request->query('host');
    $redirectUrl = $host
        ? Utils::getEmbeddedAppUrl($host)
        : 'https://' . $session->getShop() . '/admin/apps/' . Context::$API_KEY;

    return redirect($redirectUrl);

    
});

Route::post('/sync', function (\Illuminate\Http\Request $request) {
    $shop = Utils::sanitizeShopDomain($request->input('shop', ''));
    if (!$shop) {
        return response()->json(['error' => 'Missing shop'], 400);
    }

    WidgetSettings::updateOrCreate(['shop' => $shop], ['sync_status' => 'processing']);
    SyncProductsJob::dispatch($shop);

    return response()->json(['status' => 'processing']);
});

Route::get('/sync/status', function (\Illuminate\Http\Request $request) {
    $shop = Utils::sanitizeShopDomain($request->query('shop', ''));
    $settings = WidgetSettings::where('shop', $shop)->first();

    return response()->json([
        'status' => $settings->sync_status ?? 'idle',
        'last_synced_at' => $settings->last_synced_at,
    ]);
});
