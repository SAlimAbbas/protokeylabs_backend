<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\WebhookEvent;
use App\Services\AuditService;
use App\Services\OrderService;
use App\Services\RazorpayPaymentService;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class RazorpayWebhookController extends Controller
{
    public function __construct(
        protected RazorpayPaymentService $paymentService,
        protected OrderService $orderService,
        protected AuditService $auditService
    ) {}

    public function handle(Request $request): JsonResponse
    {
        $rawBody = $request->getContent();
        $signature = $request->header('X-Razorpay-Signature');

        if (!$this->paymentService->verifyWebhookSignature($rawBody, $signature)) {
            $this->auditService->log(
                action: 'webhook.razorpay.invalid_signature',
                actorType: 'system',
                request: $request
            );

            return response()->json(['status' => 'invalid_signature'], 401);
        }

        $payload = json_decode($rawBody, true);
        if (!is_array($payload)) {
            return response()->json(['status' => 'invalid_payload'], 400);
        }

        $event = $payload['event'] ?? null;
        $payment = $payload['payload']['payment']['entity'] ?? [];
        $eventId = $request->header('X-Razorpay-Event-Id')
            ?: ($event . ':' . ($payment['id'] ?? sha1($rawBody)));

        return DB::transaction(function () use ($event, $eventId, $payment, $payload, $request) {
            try {
                WebhookEvent::create([
                    'provider' => 'razorpay',
                    'event_id' => $eventId,
                    'event_type' => $event,
                    'payload' => $payload,
                    'processed_at' => now(),
                ]);
            } catch (QueryException $e) {
                return response()->json(['status' => 'duplicate_ignored'], 200);
            }

            $razorpayOrderId = $payment['order_id'] ?? null;
            if (!$razorpayOrderId) {
                return response()->json(['status' => 'ok'], 200);
            }

            $order = Order::where('razorpay_order_id', $razorpayOrderId)
                ->lockForUpdate()
                ->first();

            if (!$order) {
                return response()->json(['status' => 'ok'], 200);
            }

            if ($event === 'payment.captured') {
                if (($payment['status'] ?? 'captured') !== 'captured') {
                    return response()->json(['status' => 'payment_not_captured'], 422);
                }

                $actualAmountPaise = isset($payment['amount']) ? (int) $payment['amount'] : -1;
                $actualCurrency = strtoupper((string) ($payment['currency'] ?? ''));

                $result = $this->orderService->applyVerifiedPayment(
                    orderId: $order->id,
                    paymentId: (string) ($payment['id'] ?? $order->razorpay_payment_id ?? ''),
                    signature: null,
                    amountPaise: $actualAmountPaise,
                    currency: $actualCurrency,
                    note: 'Payment captured via Razorpay webhook.'
                );

                if ($result['outcome'] === 'mismatch') {
                    $expected = $this->orderService->resolveExpectedGatewayCharge($order);
                    $this->auditService->log(
                        action: 'webhook.razorpay.amount_mismatch',
                        actorType: 'system',
                        targetType: 'order',
                        targetId: $order->id,
                        metadata: [
                            'expected_amount' => $expected['amount_subunits'],
                            'actual_amount' => $actualAmountPaise,
                            'expected_currency' => $expected['currency'],
                            'actual_currency' => $actualCurrency,
                        ],
                        request: $request
                    );

                    return response()->json(['status' => 'amount_mismatch'], 422);
                }

                if ($result['outcome'] === 'invalid_state') {
                    return response()->json(['status' => 'invalid_order_state'], 409);
                }
            } elseif ($event === 'payment.failed') {
                if ($order->status === 'pending' && $order->payment_status !== 'paid' && $order->payment_status !== 'refunded') {
                    $order->update(['payment_status' => 'failed']);
                }
            }

            return response()->json(['status' => 'ok'], 200);
        });
    }
}
