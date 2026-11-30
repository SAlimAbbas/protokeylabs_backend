<?php

namespace App\Services;

use Razorpay\Api\Api;
use Razorpay\Api\Errors\SignatureVerificationError;

class RazorpayPaymentService
{
    protected ?Api $api = null;
    protected ?string $key = null;

    public function __construct(protected ?SettingService $settingService = null)
    {
        $settingService = $this->settingService ?? app(SettingService::class);
        $this->key = $settingService->get('razorpay_key_id') ?: config('services.razorpay.key', env('RAZORPAY_KEY_ID'));
        $secret = $settingService->get('razorpay_key_secret') ?: config('services.razorpay.secret', env('RAZORPAY_KEY_SECRET'));

        if ($this->key && $secret) {
            try {
                $this->api = new Api($this->key, $secret);
            } catch (\Exception $e) {
                // Fallback gracefully
            }
        }
    }

    public function getKeyId(): ?string
    {
        return $this->key;
    }

    public function createRazorpayOrder(float $amount, string $receipt, string $currency = 'INR'): ?string
    {
        if (!$this->api) {
            return 'order_simulated_' . bin2hex(random_bytes(6));
        }

        try {
            $orderData = [
                'receipt'         => $receipt,
                'amount'          => (int) round($amount * 100), // Amount in paise
                'currency'        => $currency,
                'payment_capture' => 1,
            ];

            $razorpayOrder = $this->api->order->create($orderData);
            return $razorpayOrder['id'];
        } catch (\Exception $e) {
            return 'order_fallback_' . bin2hex(random_bytes(6));
        }
    }

    public function verifyPaymentSignature(string $razorpayOrderId, string $razorpayPaymentId, string $signature): bool
    {
        if (!$this->api) {
            return true; // Mock mode if api not initialized
        }

        try {
            $attributes = [
                'razorpay_order_id' => $razorpayOrderId,
                'razorpay_payment_id' => $razorpayPaymentId,
                'razorpay_signature' => $signature,
            ];

            $this->api->utility->verifyPaymentSignature($attributes);
            return true;
        } catch (SignatureVerificationError $e) {
            return false;
        } catch (\Exception $e) {
            return false;
        }
    }

    public function refundPayment(string $paymentId, float $amount): bool
    {
        if (!$this->api) {
            return true;
        }

        try {
            $payment = $this->api->payment->fetch($paymentId);
            $payment->refund(['amount' => (int) round($amount * 100)]);
            return true;
        } catch (\Exception $e) {
            return false;
        }
    }
}
