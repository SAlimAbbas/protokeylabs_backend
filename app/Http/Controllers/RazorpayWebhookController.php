<?php

namespace App\Http\Controllers;

use App\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RazorpayWebhookController extends Controller
{
    public function handle(Request $request): JsonResponse
    {
        $payload = $request->all();
        $event = $payload['event'] ?? null;

        if ($event === 'payment.captured') {
            $payment = $payload['payload']['payment']['entity'] ?? [];
            $razorpayOrderId = $payment['order_id'] ?? null;

            if ($razorpayOrderId) {
                $order = Order::where('razorpay_order_id', $razorpayOrderId)->first();
                if ($order && $order->payment_status !== 'paid') {
                    $order->update([
                        'payment_status' => 'paid',
                        'status' => 'confirmed',
                        'razorpay_payment_id' => $payment['id'],
                        'confirmed_at' => now(),
                    ]);
                }
            }
        } elseif ($event === 'payment.failed') {
            $payment = $payload['payload']['payment']['entity'] ?? [];
            $razorpayOrderId = $payment['order_id'] ?? null;

            if ($razorpayOrderId) {
                $order = Order::where('razorpay_order_id', $razorpayOrderId)->first();
                if ($order) {
                    $order->update(['payment_status' => 'failed']);
                }
            }
        }

        return response()->json(['status' => 'ok'], 200);
    }
}
