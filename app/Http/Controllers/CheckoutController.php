<?php

namespace App\Http\Controllers;

use App\Models\Address;
use App\Models\Order;
use App\Services\CartService;
use App\Services\OrderService;
use App\Services\RazorpayPaymentService;
use App\Services\SettingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CheckoutController extends Controller
{
    public function __construct(
        protected CartService $cartService,
        protected OrderService $orderService,
        protected SettingService $settingService,
        protected RazorpayPaymentService $razorpayService
    ) {}

    public function index(Request $request): Response|RedirectResponse
    {
        $user = $request->user();
        $items = $this->cartService->getCart($user, $request->session()->getId());

        if ($items->isEmpty()) {
            return redirect()->route('cart.index')->with('error', 'Your shelf is empty.');
        }

        $addresses = $user ? $user->addresses : [];
        $codEnabled = (bool) $this->settingService->get('cod_enabled', true);

        return Inertia::render('Checkout/Index', [
            'cartItems' => $items,
            'addresses' => $addresses,
            'codEnabled' => $codEnabled,
            'coupon' => $request->session()->get('coupon'),
            'razorpayKey' => config('services.razorpay.key', env('RAZORPAY_KEY_ID')),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'email' => 'required_without:user|email',
            'shipping_name' => 'required|string|max:255',
            'shipping_phone' => 'required|string|max:20',
            'shipping_address_line1' => 'required|string',
            'shipping_city' => 'required|string',
            'shipping_state' => 'required|string',
            'shipping_pincode' => 'required|string',
            'shipping_country' => 'required|string',
            'shipping_method' => 'required|in:standard,express',
            'payment_method' => 'required|in:razorpay,cod',
        ]);

        $user = $request->user();
        $cartItems = $this->cartService->getCart($user, $request->session()->getId());

        if ($cartItems->isEmpty()) {
            return redirect()->route('cart.index')->with('error', 'Your shelf is empty.');
        }

        $itemsPayload = $cartItems->map(fn ($item) => [
            'product_id' => $item->product_id,
            'qty' => $item->qty,
        ])->toArray();

        $couponData = $request->session()->get('coupon');

        $orderData = array_merge($request->all(), [
            'items' => $itemsPayload,
            'coupon_code' => $couponData ? $couponData['code'] : null,
        ]);

        try {
            $order = $this->orderService->createOrder($orderData, $user);

            // If COD, mark confirmed directly
            if ($order->payment_method === 'cod') {
                $order->status = 'confirmed';
                $order->confirmed_at = now();
                $order->save();

                $this->cartService->clearCart($user, $request->session()->getId());
                $request->session()->forget('coupon');

                return redirect()->route('checkout.success', ['order' => $order->order_number]);
            }

            // If Razorpay, initialize gateway order
            $razorpayOrderId = $this->razorpayService->createRazorpayOrder($order->total, $order->order_number);
            $order->razorpay_order_id = $razorpayOrderId;
            $order->save();

            $this->cartService->clearCart($user, $request->session()->getId());
            $request->session()->forget('coupon');

            return redirect()->route('checkout.success', ['order' => $order->order_number]);
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }
    }

    public function success(Request $request): Response
    {
        $orderNumber = $request->query('order');
        $order = Order::with('items')->where('order_number', $orderNumber)->first();

        return Inertia::render('Checkout/Success', [
            'order' => $order,
            'orderNumber' => $orderNumber,
        ]);
    }
}
