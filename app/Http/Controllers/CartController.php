<?php

namespace App\Http\Controllers;

use App\Services\CartService;
use App\Services\CouponService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CartController extends Controller
{
    public function __construct(
        protected CartService $cartService,
        protected CouponService $couponService
    ) {}

    public function index(Request $request): Response
    {
        $items = $this->cartService->getCart($request->user(), $request->session()->getId());
        $subtotal = $items->sum(fn ($i) => $i->product->price * $i->qty);

        $appliedCoupon = $request->session()->get('coupon');
        $discount = 0;
        if ($appliedCoupon) {
            $couponRes = $this->couponService->validateCoupon($appliedCoupon['code'], $subtotal, $request->user());
            if ($couponRes['valid']) {
                $discount = $couponRes['discount_amount'];
            } else {
                $request->session()->forget('coupon');
            }
        }

        return Inertia::render('Cart/Index', [
            'cartItems' => $items,
            'subtotal' => $subtotal,
            'discount' => $discount,
            'appliedCoupon' => $request->session()->get('coupon'),
        ]);
    }

    public function store(Request $request): JsonResponse|RedirectResponse
    {
        $request->validate([
            'product_id' => 'required|exists:products,id',
            'qty' => 'required|integer|min:1',
        ]);

        $item = $this->cartService->addItem(
            $request->user(),
            $request->session()->getId(),
            $request->product_id,
            $request->qty
        );

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Figure added to your shelf!',
                'item' => $item,
            ]);
        }

        return back()->with('success', 'Figure added to your shelf!');
    }

    public function update(Request $request, int $productId): JsonResponse|RedirectResponse
    {
        $request->validate([
            'qty' => 'required|integer|min:0',
        ]);

        $item = $this->cartService->updateQty(
            $request->user(),
            $request->session()->getId(),
            $productId,
            $request->qty
        );

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'item' => $item]);
        }

        return back();
    }

    public function destroy(Request $request, int $productId): JsonResponse|RedirectResponse
    {
        $this->cartService->removeItem($request->user(), $request->session()->getId(), $productId);

        if ($request->wantsJson()) {
            return response()->json(['success' => true]);
        }

        return back()->with('info', 'Figure removed from shelf.');
    }

    public function clear(Request $request): RedirectResponse
    {
        $this->cartService->clearCart($request->user(), $request->session()->getId());
        $request->session()->forget('coupon');
        return back()->with('info', 'Shelf cleared.');
    }

    public function applyCoupon(Request $request): JsonResponse|RedirectResponse
    {
        $request->validate(['code' => 'required|string']);

        $items = $this->cartService->getCart($request->user(), $request->session()->getId());
        $subtotal = $items->sum(fn ($i) => $i->product->price * $i->qty);

        $result = $this->couponService->validateCoupon($request->code, $subtotal, $request->user());

        if (!$result['valid']) {
            if ($request->wantsJson()) {
                return response()->json(['success' => false, 'message' => $result['message']], 422);
            }
            return back()->with('error', $result['message']);
        }

        $request->session()->put('coupon', [
            'code' => $result['coupon']->code,
            'type' => $result['coupon']->type,
            'value' => $result['coupon']->value,
            'discount_amount' => $result['discount_amount'],
        ]);

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'coupon' => $request->session()->get('coupon')]);
        }

        return back()->with('success', 'Promotional code applied!');
    }

    public function removeCoupon(Request $request): JsonResponse|RedirectResponse
    {
        $request->session()->forget('coupon');

        if ($request->wantsJson()) {
            return response()->json(['success' => true]);
        }

        return back()->with('info', 'Coupon removed.');
    }
}
