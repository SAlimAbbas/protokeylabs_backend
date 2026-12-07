<?php

namespace App\Services;

use Razorpay\Api\Api;
use Razorpay\Api\Errors\SignatureVerificationError;

class RazorpayPaymentService
{
    protected ?Api $api = null;
    protected ?string $key = null;
    protected ?string $secret = null;
    protected ?string $webhookSecret = null;
    protected string $currency = 'INR';
    protected bool $onlineEnabled = false;

    public function __construct(?Api $api = null)
    {
        $this->key = config('services.razorpay.key') ?: null;
        $this->secret = config('services.razorpay.secret') ?: null;
        $this->webhookSecret = config('services.razorpay.webhook_secret') ?: null;
        $this->currency = strtoupper((string) config('services.razorpay.currency', 'INR'));
        $this->onlineEnabled = (bool) config('services.razorpay.online_enabled', false);

        if ($api !== null) {
            $this->api = $api;
        } elseif ($this->key && $this->secret) {
            $this->api = new Api($this->key, $this->secret);
        }
    }

    public function isConfigured(): bool
    {
        return !empty($this->key) && !empty($this->secret) && $this->api !== null;
    }

    public function isOnlineEnabled(): bool
    {
        return $this->onlineEnabled && $this->isConfigured();
    }

    public function getKeyId(): ?string
    {
        return $this->key;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function createRazorpayOrder(float $amount, string $receipt, ?string $currency = null, ?int $amountSubunits = null): string
    {
        if (!$this->isOnlineEnabled()) {
            throw new \RuntimeException('Online payment gateway is disabled or not configured.');
        }

        $orderCurrency = strtoupper($currency ?: $this->currency);
        $subunits = $amountSubunits ?? $this->toSubunits($amount, $orderCurrency);
        $razorpayOrder = $this->api->order->create([
            'receipt' => $receipt,
            'amount' => $subunits,
            'currency' => $orderCurrency,
            'payment_capture' => 1,
        ]);

        if (empty($razorpayOrder['id'])) {
            throw new \RuntimeException('Payment gateway did not return an order ID.');
        }

        return (string) $razorpayOrder['id'];
    }

    public function verifyPaymentSignature(string $razorpayOrderId, string $razorpayPaymentId, string $signature): bool
    {
        if (!$this->isConfigured()) {
            return false;
        }

        try {
            $this->api->utility->verifyPaymentSignature([
                'razorpay_order_id' => $razorpayOrderId,
                'razorpay_payment_id' => $razorpayPaymentId,
                'razorpay_signature' => $signature,
            ]);

            return true;
        } catch (SignatureVerificationError|\Throwable $e) {
            return false;
        }
    }

    public function fetchPayment(string $paymentId): ?array
    {
        if (!$this->isConfigured()) {
            return null;
        }

        try {
            $payment = $this->api->payment->fetch($paymentId);

            return [
                'id' => $payment['id'] ?? null,
                'order_id' => $payment['order_id'] ?? null,
                'amount' => isset($payment['amount']) ? (int) $payment['amount'] : null,
                'currency' => isset($payment['currency']) ? strtoupper((string) $payment['currency']) : null,
                'status' => $payment['status'] ?? null,
                'captured' => (bool) ($payment['captured'] ?? false),
            ];
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function verifyWebhookSignature(string $rawBody, ?string $signature): bool
    {
        if (empty($this->webhookSecret) || empty($signature)) {
            return false;
        }

        $expected = hash_hmac('sha256', $rawBody, $this->webhookSecret);

        return hash_equals($expected, $signature);
    }

    public function refundPayment(string $paymentId, float $amount, ?string $currency = null, ?int $amountSubunits = null): ?string
    {
        if (!$this->isConfigured()) {
            return null;
        }

        try {
            $payment = $this->api->payment->fetch($paymentId);
            $refundCurrency = strtoupper((string) ($currency ?: ($payment['currency'] ?? $this->currency)));
            $subunits = $amountSubunits ?? $this->toSubunits($amount, $refundCurrency);
            $refund = $payment->refund(['amount' => $subunits]);

            return !empty($refund['id']) ? (string) $refund['id'] : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    protected function toSubunits(float $amount, string $currency): int
    {
        $upper = strtoupper(trim($currency));
        $decimals = in_array($upper, ['JPY', 'KRW', 'VND', 'ISK', 'CLP', 'PYG', 'UGX', 'RWF'], true)
            ? 0
            : (in_array($upper, ['KWD', 'BHD', 'OMR', 'JOD', 'TND'], true) ? 3 : 2);

        return (int) round($amount * (10 ** $decimals));
    }
}
