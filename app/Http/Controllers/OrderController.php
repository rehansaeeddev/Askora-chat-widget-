<?php

namespace App\Http\Controllers;

use App\Services\OrderLookupService;
use Illuminate\Http\Request;

class OrderController extends Controller
{
    public function status(Request $request, OrderLookupService $orderLookup)
    {
        $shop = $request->query('shop');
        $loggedInCustomerId = $request->query('logged_in_customer_id');

        $orderNumber = trim((string) $request->input('order_number', ''));
        $email = trim((string) $request->input('email', ''));

        if (!$orderNumber) {
            return response()->json([
                'answer' => 'Sure - can you share your order number so I can look that up for you?',
            ]);
        }

        if (!$loggedInCustomerId && !$email) {
            return response()->json([
                'answer' => 'To protect your privacy, I also need the email address used at checkout for that order.',
            ]);
        }

        $answer = $orderLookup->lookup($shop, $loggedInCustomerId, $orderNumber, $email);

        return response()->json(['answer' => $answer]);
    }
}
