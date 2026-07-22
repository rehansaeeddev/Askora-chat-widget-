<?php

namespace App\Http\Controllers;

use App\Models\ChatQuestion;
use App\Models\WidgetEvent;
use Illuminate\Http\Request;
use Shopify\Utils;

class AnalyticsController extends Controller
{
    public function index(Request $request)
    {
        $shop = Utils::sanitizeShopDomain($request->query('shop', ''));

        if (!$shop) {
            return response('Missing shop parameter.', 400);
        }

        $totalOpens = WidgetEvent::where('shop', $shop)->where('type', 'widget_open')->count();
        $totalQuestions = WidgetEvent::where('shop', $shop)->where('type', 'question_asked')->count();

        $last7Days = WidgetEvent::where('shop', $shop)
            ->where('created_at', '>=', now()->subDays(7))
            ->selectRaw('date(created_at) as day, type, count(*) as total')
            ->groupBy('day', 'type')
            ->orderBy('day')
            ->get();

        $recentQuestions = ChatQuestion::where('shop', $shop)
            ->orderBy('created_at', 'desc')
            ->limit(10)
            ->get(['question', 'created_at']);

        return view('analytics', [
            'shop' => $shop,
            'host' => $request->query('host', ''),
            'totalOpens' => $totalOpens,
            'totalQuestions' => $totalQuestions,
            'last7Days' => $last7Days,
            'recentQuestions' => $recentQuestions,
        ]);
    }
}
