<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\CustomOrderRequest;
use App\Models\Product;
use App\Models\Series;
use App\Services\CartService;
use App\Services\CouponService;
use App\Services\OrderService;
use App\Services\RazorpayPaymentService;
use App\Services\SettingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StorefrontApiController extends Controller
{
    public function __construct(
        protected CartService $cartService,
        protected CouponService $couponService,
        protected OrderService $orderService,
        protected RazorpayPaymentService $razorpayService,
        protected SettingService $settingService
    ) {}

    public function home(): JsonResponse
    {
        $featuredProducts = Product::with(['series', 'primaryImage', 'images', 'variations'])
            ->active()
            ->orderByDesc('is_featured')
            ->orderBy('sort_order')
            ->get();

        $heroProduct = $featuredProducts->where('is_featured', true)->first() ?? $featuredProducts->first() ?? Product::with(['series', 'primaryImage', 'images', 'variations'])->active()->first();

        $seriesList = Series::withCount(['products' => fn ($q) => $q->active()])
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get();

        return response()->json([
            'success' => true,
            'heroProduct' => $heroProduct,
            'featuredProducts' => $featuredProducts,
            'seriesList' => $seriesList,
            'settings' => [
                'free_shipping_threshold' => (float) $this->settingService->get('free_shipping_threshold', 75.0),
                'store_name' => $this->settingService->get('store_name', 'ProtoKeyLabs'),
                'google_client_id' => $this->settingService->get('google_client_id', env('GOOGLE_CLIENT_ID', '')),
            ],
        ]);
    }

    public function products(Request $request): JsonResponse
    {
        $query = Product::with(['series', 'primaryImage', 'images', 'tags', 'variations'])->active();

        // Multi-field fuzzy search query (search, q, query)
        $search = $request->input('q') ?? $request->input('search') ?? $request->input('query');
        if (!empty($search)) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('short_description', 'like', "%{$search}%")
                  ->orWhere('description', 'like', "%{$search}%")
                  ->orWhereHas('series', fn ($sq) => $sq->where('name', 'like', "%{$search}%")->orWhere('slug', 'like', "%{$search}%"))
                  ->orWhereHas('tags', fn ($tq) => $tq->where('name', 'like', "%{$search}%"));
            });
        }

        // Filter by product IDs (for wishlist and quick lookup)
        if ($request->filled('ids')) {
            $ids = is_array($request->ids) ? $request->ids : explode(',', $request->ids);
            $query->whereIn('id', $ids);
        }

        // Series filter
        if ($request->filled('series')) {
            $seriesSlugs = is_array($request->series) ? $request->series : explode(',', $request->series);
            $query->whereHas('series', fn ($q) => $q->whereIn('slug', $seriesSlugs));
        }

        // Category filter
        if ($request->filled('category')) {
            $query->whereHas('category', fn ($q) => $q->where('slug', $request->category));
        }

        // Price range
        if ($request->filled('min_price')) {
            $query->where('price', '>=', (float) $request->min_price);
        }
        if ($request->filled('max_price')) {
            $query->where('price', '<=', (float) $request->max_price);
        }

        // In-stock only
        if ($request->boolean('in_stock')) {
            $query->where('stock_qty', '>', 0);
        }

        // Sorting
        $sort = $request->input('sort', 'featured');
        match ($sort) {
            'price_asc' => $query->orderBy('price', 'asc'),
            'price_desc' => $query->orderBy('price', 'desc'),
            'newest' => $query->orderBy('created_at', 'desc'),
            'rating' => $query->withAvg('reviews', 'rating')->orderByDesc('reviews_avg_rating'),
            default => $query->orderBy('sort_order')->orderBy('is_featured', 'desc'),
        };

        $products = $query->paginate($request->input('per_page', 12));

        $allSeries = Series::withCount(['products' => fn ($q) => $q->active()])
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get();

        $allCategories = Category::where('is_active', true)->orderBy('sort_order')->get();

        return response()->json([
            'success' => true,
            'products' => $products,
            'series' => $allSeries,
            'categories' => $allCategories,
        ]);
    }

    public function product(string $slug): JsonResponse
    {
        $product = Product::with(['series', 'category', 'images', 'tags', 'reviews.user', 'variations'])
            ->where('slug', $slug)
            ->active()
            ->firstOrFail();

        $product->increment('view_count');

        $relatedProducts = Product::with(['series', 'primaryImage', 'images', 'variations'])
            ->active()
            ->where('id', '!=', $product->id)
            ->where(function ($q) use ($product) {
                if ($product->series_id) {
                    $q->where('series_id', $product->series_id);
                }
            })
            ->take(4)
            ->get();

        return response()->json([
            'success' => true,
            'product' => $product,
            'relatedProducts' => $relatedProducts,
        ]);
    }

    public function series(): JsonResponse
    {
        $series = Series::withCount(['products' => fn ($q) => $q->active()])
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get();

        return response()->json(['success' => true, 'series' => $series]);
    }

    public function categories(): JsonResponse
    {
        $categories = Category::where('is_active', true)->orderBy('sort_order')->get();
        return response()->json(['success' => true, 'categories' => $categories]);
    }

    public function validateCoupon(Request $request): JsonResponse
    {
        $request->validate([
            'code' => 'required|string',
            'subtotal' => 'required|numeric',
        ]);

        $res = $this->couponService->validateCoupon(
            $request->code,
            (float) $request->subtotal,
            $request->user()
        );

        if (!$res['valid']) {
            return response()->json(['success' => false, 'message' => $res['message']], 422);
        }

        return response()->json([
            'success' => true,
            'coupon' => [
                'code' => $res['coupon']->code,
                'type' => $res['coupon']->type,
                'value' => (float) $res['coupon']->value,
                'discount_amount' => (float) $res['discount_amount'],
            ],
            'message' => $res['message'],
        ]);
    }

    public function checkout(Request $request): JsonResponse
    {
        $request->validate([
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|exists:products,id',
            'items.*.qty' => 'required|integer|min:1',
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

        try {
            $user = $this->resolveCustomer($request);
            $order = $this->orderService->createOrder($request->all(), $user);

            if ($order->payment_method === 'cod') {
                $order->status = 'confirmed';
                $order->confirmed_at = now();
                $order->save();

                return response()->json([
                    'success' => true,
                    'order' => $order->load('items'),
                    'order_number' => $order->order_number,
                    'payment_type' => 'cod',
                ]);
            }

            // Create Razorpay Gateway order
            $razorpayOrderId = $this->razorpayService->createRazorpayOrder($order->total, $order->order_number);
            $order->razorpay_order_id = $razorpayOrderId;
            $order->save();

            $razorpayKey = $this->settingService->get('razorpay_key_id') ?: config('services.razorpay.key', env('RAZORPAY_KEY_ID'));

            return response()->json([
                'success' => true,
                'order' => $order->load('items'),
                'order_number' => $order->order_number,
                'payment_type' => 'razorpay',
                'razorpay_order_id' => $razorpayOrderId,
                'razorpay_key' => $razorpayKey,
                'amount' => (int) round($order->total * 100),
            ]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function verifyPayment(Request $request): JsonResponse
    {
        $request->validate([
            'order_number' => 'required|exists:orders,order_number',
            'razorpay_order_id' => 'required|string',
            'razorpay_payment_id' => 'required|string',
            'razorpay_signature' => 'required|string',
        ]);

        $order = \App\Models\Order::where('order_number', $request->order_number)->firstOrFail();

        $verified = $this->razorpayService->verifyPaymentSignature(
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

            return response()->json([
                'success' => true,
                'message' => 'Payment verified successfully.',
                'order' => $order,
            ]);
        }

        $order->update(['payment_status' => 'failed']);
        return response()->json(['success' => false, 'message' => 'Payment signature verification failed.'], 400);
    }

    public function customOrder(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email',
            'phone' => 'nullable|string|max:20',
            'character_name' => 'required|string|max:255',
            'series_reference' => 'nullable|string|max:255',
            'size_preference' => 'required|in:chibi,standard,large',
            'budget_range' => 'nullable|string',
            'notes' => 'nullable|string',
            'reference_images.*' => 'nullable|image|max:5120',
        ]);

        $imageUrls = [];
        if ($request->hasFile('reference_images')) {
            foreach ($request->file('reference_images') as $file) {
                $path = $file->store('custom-orders', 'public');
                $imageUrls[] = asset('storage/' . $path);
            }
        }

        $customOrder = CustomOrderRequest::create([
            'user_id' => $request->user()?->id,
            'name' => $validated['name'],
            'email' => $validated['email'],
            'phone' => $validated['phone'] ?? '',
            'character_name' => $validated['character_name'],
            'series_reference' => $validated['series_reference'],
            'size_preference' => $validated['size_preference'],
            'budget_range' => $validated['budget_range'],
            'notes' => $validated['notes'],
            'reference_images' => $imageUrls,
            'status' => 'new',
        ]);

        return response()->json([
            'success' => true,
            'reference_number' => $customOrder->reference_number,
            'message' => 'Commission request submitted successfully!',
        ]);
    }

    public function contact(Request $request): JsonResponse
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email',
            'subject' => 'required|string',
            'message' => 'required|string|min:10',
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Your message has been sent to our artisans. We will reply within 24 hours.',
        ]);
    }

    protected function resolveCustomer(Request $request): ?\App\Models\User
    {
        $token = $request->bearerToken() ?? $request->header('X-Auth-Token');
        if ($token) {
            $user = \App\Models\User::where('remember_token', $token)->first();
            if ($user && $user->is_active) return $user;
        }

        return $request->user();
    }
}
