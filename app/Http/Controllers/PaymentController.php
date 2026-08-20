<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Services\RazorpayPaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class PaymentController extends Controller
{
    public function __construct(protected RazorpayPaymentService $paymentService) {}

    public function verify(Request $request): JsonResponse|RedirectResponse
    {
        $request->validate([
            'order_number' => 'required|exists:orders,order_number',
            'razorpay_order_id' => 'required|string',
            'razorpay_payment_id' => 'required|string',
            'razorpay_signature' => 'required|string',
        ]);

        $order = Order::where('order_number', $request->order_number)->firstOrFail();

        $verified = $this->paymentService->verifyPaymentSignature(
            $request->razorpay_order_id,
            $request->razorpay_payment_id,
            $request->razorpay_signature
        );

        if ($verified) {
            $order->update([
                'payment_status' => 'paid',
                'status' => 'confirmed',
                'razorpay_payment_id' => $request->razorpay_payment_id,
                'razorpay_signature' => $request->razorpay_signature,
                'confirmed_at' => now(),
            ]);

            if ($request->wantsJson()) {
                return response()->json(['success' => true, 'redirect' => route('checkout.success', ['order' => $order->order_number])]);
            }

            return redirect()->route('checkout.success', ['order' => $order->order_number]);
        }

        $order->update(['payment_status' => 'failed']);

        if ($request->wantsJson()) {
            return response()->json(['success' => false, 'message' => 'Payment signature verification failed.'], 400);
        }

        return redirect()->route('checkout.index')->with('error', 'Payment verification failed. Please try again.');
    }
}
