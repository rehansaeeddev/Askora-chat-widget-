<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\WidgetEvent;
use App\Models\WidgetSettings;
use App\Services\ChatAnswerResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Shopify\Utils;

class WidgetSettingsController extends Controller
{
    /**
     * Sanitize the shop param and load its offline session, same guard every
     * merchant-facing page needs. Returns the shop domain, or a response to
     * send back to the caller (missing-param error, or a redirect to /auth)
     * when there's no valid session.
     */
    private function requireShop(Request $request): string|Response
    {
        $shop = Utils::sanitizeShopDomain($request->query('shop', ''));

        if (!$shop) {
            return response('Missing shop parameter.', 400);
        }

        $session = Utils::loadOfflineSession($shop);

        if (!$session || !$session->getAccessToken()) {
            return redirect('/auth?shop=' . urlencode($shop));
        }

        return $shop;
    }

    public function dashboard(Request $request, ChatAnswerResolver $resolver)
    {
        $shop = $this->requireShop($request);

        if ($shop instanceof Response) {
            return $shop;
        }

        $settings = WidgetSettings::firstOrCreate(['shop' => $shop]);

        $totalOpens = WidgetEvent::where('shop', $shop)->where('type', 'widget_open')->count();
        $totalQuestions = WidgetEvent::where('shop', $shop)->where('type', 'question_asked')->count();

        $totalProducts = (int) (DB::connection('pgsql_rag')->selectOne(
            "SELECT count(*) as total FROM knowledge_base WHERE shop_id = ? AND source_type = 'product'",
            [$shop]
        )->total ?? 0);

        $pendingConversations = Conversation::where('shop', $shop)
            ->whereIn('status', ['handoff_requested', 'with_human'])
            ->count();

        $recentConversations = Conversation::where('shop', $shop)
            ->orderByDesc('updated_at')
            ->limit(5)
            ->get(['session_token', 'status', 'updated_at']);

        // Captured automatically (order lookups, handoff timeout follow-up)
        // - never behind a forced sign-in wall, unlike some competing chat
        // apps where customers now have to log in before a merchant can
        // even see who they're talking to.
        $leadsCaptured = Conversation::where('shop', $shop)
            ->whereNotNull('customer_email')
            ->count();

        return view('dashboard', [
            'shop' => $shop,
            'host' => $request->query('host', ''),
            'settings' => $settings,
            'totalOpens' => $totalOpens,
            'totalQuestions' => $totalQuestions,
            'totalProducts' => $totalProducts,
            'pendingConversations' => $pendingConversations,
            'recentConversations' => $recentConversations,
            'businessHours' => $resolver->formatBusinessHours($settings),
            'leadsCaptured' => $leadsCaptured,
        ]);
    }

    public function index(Request $request)
    {
        $shop = $this->requireShop($request);

        if ($shop instanceof Response) {
            return $shop;
        }

        $settings = WidgetSettings::firstOrCreate(['shop' => $shop]);

        return view('settings', [
            'settings' => $settings,
            'shop' => $shop,
            'host' => $request->query('host', ''),
        ]);
    }

    public function manual(Request $request)
    {
        $shop = $this->requireShop($request);

        if ($shop instanceof Response) {
            return $shop;
        }

        return view('manual', [
            'shop' => $shop,
            'host' => $request->query('host', ''),
        ]);
    }

    private const DAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

    public function update(Request $request)
    {
        $data = $request->validate([
            'shop' => 'required|string',
            'host' => 'nullable|string',
            'welcome_message' => 'required|string|max:255',
            'offline_message' => 'required|string|max:255',
            'enabled' => 'nullable|boolean',
            'position' => 'required|in:bottom-right,bottom-left',
            'color' => 'required|string|max:20',
            'support_email' => 'nullable|email|max:255',
            'custom_instructions' => 'nullable|string|max:2000',
            'timezone' => 'nullable|string|max:64',
            'hours' => 'nullable|array',
        ]);

        $businessHours = [];
        foreach (self::DAYS as $day) {
            $dayInput = $request->input("hours.$day", []);
            $businessHours[$day] = [
                'closed' => $request->boolean("hours.$day.closed"),
                'open' => $dayInput['open'] ?? '09:00',
                'close' => $dayInput['close'] ?? '18:00',
            ];
        }

        WidgetSettings::updateOrCreate(
            ['shop' => $data['shop']],
            [
                'welcome_message' => $data['welcome_message'],
                'offline_message' => $data['offline_message'],
                'enabled' => $request->boolean('enabled'),
                'position' => $data['position'],
                'color' => $data['color'],
                'support_email' => $data['support_email'] ?? null,
                'custom_instructions' => $data['custom_instructions'] ?? null,
                'timezone' => $data['timezone'] ?: 'UTC',
                'business_hours' => $businessHours,
            ],
        );

        $redirectUrl = '/settings?shop=' . urlencode($data['shop']);
        if (!empty($data['host'])) {
            $redirectUrl .= '&host=' . urlencode($data['host']);
        }

        return redirect($redirectUrl);
    }
}
