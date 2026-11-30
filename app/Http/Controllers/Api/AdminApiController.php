<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AdminUser;
use App\Models\Category;
use App\Models\Coupon;
use App\Models\CustomOrderRequest;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductTag;
use App\Models\Review;
use App\Models\Series;
use App\Models\Setting;
use App\Models\User;
use App\Services\SettingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class AdminApiController extends Controller
{
    public function __construct(
        protected SettingService $settingService,
        protected \App\Services\CloudinaryService $cloudinaryService
    ) {}

    public function login(Request $request): JsonResponse
    {
        $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
        ]);

        $admin = AdminUser::where('email', $request->email)->first();

        if (!$admin || !Hash::check($request->password, $admin->password)) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid administrator credentials.',
            ], 401);
        }

        $token = Str::random(60);
        $admin->remember_token = $token;
        $admin->save();

        return response()->json([
            'success' => true,
            'admin' => [
                'id' => $admin->id,
                'name' => $admin->name,
                'email' => $admin->email,
                'avatar' => $admin->avatar ?? "https://ui-avatars.com/api/?name=Admin&background=E8A03A&color=0E0E12",
                'is_super_admin' => (bool) $admin->is_super_admin,
            ],
            'token' => $token,
            'message' => 'Administrator session initialized.',
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        $admin = $this->resolveAdmin($request);
        if (!$admin) return response()->json(['message' => 'Unauthorized admin'], 401);

        return response()->json([
            'success' => true,
            'admin' => [
                'id' => $admin->id,
                'name' => $admin->name,
                'email' => $admin->email,
                'avatar' => $admin->avatar ?? "https://ui-avatars.com/api/?name=Admin&background=E8A03A&color=0E0E12",
                'is_super_admin' => (bool) $admin->is_super_admin,
            ],
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $admin = $this->resolveAdmin($request);
        if ($admin) {
            $admin->remember_token = null;
            $admin->save();
        }
        return response()->json(['success' => true]);
    }

    public function stats(Request $request): JsonResponse
    {
        $admin = $this->resolveAdmin($request);
        if (!$admin) return response()->json(['message' => 'Unauthorized admin'], 401);

        $totalRevenue = (float) Order::where('payment_status', 'paid')
            ->whereNotIn('status', ['cancelled', 'refunded'])
            ->sum('total');

        $totalOrders = Order::count();
        $totalCustomers = User::count();
        $openCommissions = CustomOrderRequest::whereIn('status', ['new', 'reviewing', 'in_production'])->count();
        $lowStockCount = Product::where('stock_qty', '<=', 5)->count();

        $recentOrders = Order::with('items')->latest()->take(6)->get();
        $lowStockProducts = Product::with('series', 'primaryImage')
            ->where('stock_qty', '<=', 5)
            ->orderBy('stock_qty', 'asc')
            ->take(5)
            ->get();

        return response()->json([
            'success' => true,
            'metrics' => [
                'totalRevenue' => $totalRevenue,
                'totalOrders' => $totalOrders,
                'totalCustomers' => $totalCustomers,
                'openCommissions' => $openCommissions,
                'lowStockCount' => $lowStockCount,
            ],
            'recentOrders' => $recentOrders,
            'lowStockProducts' => $lowStockProducts,
        ]);
    }

    // Cloudinary Media Upload (Image & Video)
    public function uploadMedia(Request $request): JsonResponse
    {
        $admin = $this->resolveAdmin($request);
        if (!$admin) return response()->json(['message' => 'Unauthorized admin'], 401);

        $request->validate([
            'file' => 'required|file|mimes:jpeg,png,jpg,gif,webp,mp4,webm,mov,ogg|max:102400', // 100MB max
            'folder' => 'nullable|string',
        ]);

        $file = $request->file('file');
        $folder = $request->input('folder', 'protokeylabs/products');

        $result = $this->cloudinaryService->uploadMedia($file, $folder);

        return response()->json($result);
    }

    public function cloudinarySignature(Request $request): JsonResponse
    {
        $admin = $this->resolveAdmin($request);
        if (!$admin) return response()->json(['message' => 'Unauthorized admin'], 401);

        $params = $request->input('params', $request->all());
        if (isset($params['params'])) {
            $params = $params['params'];
        }

        $sigData = $this->cloudinaryService->generateSignature($params);

        return response()->json([
            'success' => true,
            'signature' => $sigData['signature'],
            'api_key' => $sigData['api_key'],
            'cloud_name' => $sigData['cloud_name'],
            'timestamp' => $sigData['timestamp'],
        ]);
    }

    // Products CRUD
    public function getProducts(Request $request): JsonResponse
    {
        $admin = $this->resolveAdmin($request);
        if (!$admin) return response()->json(['message' => 'Unauthorized admin'], 401);

        $products = Product::with(['series', 'category', 'images', 'primaryImage', 'variations'])
            ->orderBy('sort_order')
            ->latest()
            ->get();

        return response()->json(['success' => true, 'products' => $products]);
    }

    public function storeProduct(Request $request): JsonResponse
    {
        $admin = $this->resolveAdmin($request);
        if (!$admin) return response()->json(['message' => 'Unauthorized admin'], 401);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'series_id' => 'nullable|exists:series,id',
            'category_id' => 'nullable|exists:categories,id',
            'price' => 'required|numeric',
            'compare_price' => 'nullable|numeric',
            'sku' => 'nullable|string|unique:products,sku',
            'short_description' => 'required|string',
            'description' => 'required|string',
            'stock_qty' => 'required|integer|min:0',
            'low_stock_threshold' => 'nullable|integer',
            'weight_kg' => 'nullable|numeric',
            'height_cm' => 'nullable|numeric',
            'material' => 'nullable|string',
            'is_active' => 'boolean',
            'is_featured' => 'boolean',
            'is_new_arrival' => 'boolean',
            'images' => 'nullable|array',
            'variations' => 'nullable|array',
        ]);

        $product = Product::create($validated);

        // Save Media (Images & Videos)
        if (!empty($validated['images'])) {
            foreach ($validated['images'] as $idx => $img) {
                $url = is_array($img) ? ($img['url'] ?? '') : $img;
                $mediaType = is_array($img) ? ($img['media_type'] ?? (str_contains($url, '.mp4') || str_contains($url, '/video/') ? 'video' : 'image')) : 'image';
                $thumbUrl = is_array($img) ? ($img['thumbnail_url'] ?? null) : null;
                $isPrimary = is_array($img) ? ($img['is_primary'] ?? ($idx === 0)) : ($idx === 0);

                if ($url) {
                    ProductImage::create([
                        'product_id' => $product->id,
                        'url' => $url,
                        'media_type' => $mediaType,
                        'thumbnail_url' => $thumbUrl,
                        'is_primary' => $isPrimary,
                        'sort_order' => $idx,
                    ]);
                }
            }
        }

        // Save Scale / Height Variations with Dynamic Pricing
        if (!empty($validated['variations'])) {
            foreach ($validated['variations'] as $idx => $v) {
                \App\Models\ProductVariation::create([
                    'product_id' => $product->id,
                    'scale' => $v['scale'] ?? '1/6',
                    'scale_label' => $v['scale_label'] ?? (($v['scale'] ?? '1/6') . ' Scale (' . ($v['height_cm'] ?? $product->height_cm) . ' cm)'),
                    'height_cm' => $v['height_cm'] ?? $product->height_cm,
                    'price' => $v['price'] ?? $product->price,
                    'compare_price' => $v['compare_price'] ?? null,
                    'sku' => $v['sku'] ?? ($product->sku . '-' . ($v['scale'] ?? $idx)),
                    'stock_qty' => $v['stock_qty'] ?? $product->stock_qty,
                    'is_default' => !empty($v['is_default']) || $idx === 0,
                    'sort_order' => $idx,
                ]);
            }
        } else {
            // Create a default variation matching base figure
            \App\Models\ProductVariation::create([
                'product_id' => $product->id,
                'scale' => '1/6',
                'scale_label' => '1/6 Scale Standard (' . ($product->height_cm ?? 26.0) . ' cm)',
                'height_cm' => $product->height_cm ?? 26.0,
                'price' => $product->price,
                'compare_price' => $product->compare_price,
                'sku' => $product->sku,
                'stock_qty' => $product->stock_qty,
                'is_default' => true,
                'sort_order' => 0,
            ]);
        }

        return response()->json([
            'success' => true,
            'product' => $product->load(['series', 'images', 'primaryImage', 'variations']),
            'message' => 'Figure and scale variations created!',
        ]);
    }

    public function updateProduct(Request $request, int $id): JsonResponse
    {
        $admin = $this->resolveAdmin($request);
        if (!$admin) return response()->json(['message' => 'Unauthorized admin'], 401);

        $product = Product::findOrFail($id);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'series_id' => 'nullable|exists:series,id',
            'category_id' => 'nullable|exists:categories,id',
            'price' => 'required|numeric',
            'compare_price' => 'nullable|numeric',
            'sku' => 'nullable|string|unique:products,sku,' . $product->id,
            'short_description' => 'required|string',
            'description' => 'required|string',
            'stock_qty' => 'required|integer|min:0',
            'low_stock_threshold' => 'nullable|integer',
            'weight_kg' => 'nullable|numeric',
            'height_cm' => 'nullable|numeric',
            'material' => 'nullable|string',
            'is_active' => 'boolean',
            'is_featured' => 'boolean',
            'is_new_arrival' => 'boolean',
            'images' => 'nullable|array',
            'variations' => 'nullable|array',
        ]);

        $product->update($validated);

        // Update Media Images & Videos
        if (isset($validated['images'])) {
            $product->images()->delete();
            foreach ($validated['images'] as $idx => $img) {
                $url = is_array($img) ? ($img['url'] ?? '') : $img;
                $mediaType = is_array($img) ? ($img['media_type'] ?? (str_contains($url, '.mp4') || str_contains($url, '/video/') ? 'video' : 'image')) : 'image';
                $thumbUrl = is_array($img) ? ($img['thumbnail_url'] ?? null) : null;
                $isPrimary = is_array($img) ? ($img['is_primary'] ?? ($idx === 0)) : ($idx === 0);

                if ($url) {
                    ProductImage::create([
                        'product_id' => $product->id,
                        'url' => $url,
                        'media_type' => $mediaType,
                        'thumbnail_url' => $thumbUrl,
                        'is_primary' => $isPrimary,
                        'sort_order' => $idx,
                    ]);
                }
            }
        }

        // Update Variations
        if (isset($validated['variations'])) {
            $product->variations()->delete();
            foreach ($validated['variations'] as $idx => $v) {
                \App\Models\ProductVariation::create([
                    'product_id' => $product->id,
                    'scale' => $v['scale'] ?? '1/6',
                    'scale_label' => $v['scale_label'] ?? (($v['scale'] ?? '1/6') . ' Scale (' . ($v['height_cm'] ?? $product->height_cm) . ' cm)'),
                    'height_cm' => $v['height_cm'] ?? $product->height_cm,
                    'price' => $v['price'] ?? $product->price,
                    'compare_price' => $v['compare_price'] ?? null,
                    'sku' => $v['sku'] ?? ($product->sku . '-' . ($v['scale'] ?? $idx)),
                    'stock_qty' => $v['stock_qty'] ?? $product->stock_qty,
                    'is_default' => !empty($v['is_default']) || $idx === 0,
                    'sort_order' => $idx,
                ]);
            }
        }

        return response()->json([
            'success' => true,
            'product' => $product->load(['series', 'images', 'primaryImage', 'variations']),
            'message' => 'Figure and scale variations updated!',
        ]);
    }

    public function deleteProduct(Request $request, int $id): JsonResponse
    {
        $admin = $this->resolveAdmin($request);
        if (!$admin) return response()->json(['message' => 'Unauthorized admin'], 401);

        $product = Product::findOrFail($id);
        $product->delete();

        return response()->json(['success' => true, 'message' => 'Figure archived.']);
    }

    // Orders CRUD
    public function getOrders(Request $request): JsonResponse
    {
        $admin = $this->resolveAdmin($request);
        if (!$admin) return response()->json(['message' => 'Unauthorized admin'], 401);

        $orders = Order::with(['items', 'statusHistories', 'user'])->latest()->get();
        return response()->json(['success' => true, 'orders' => $orders]);
    }

    public function updateOrderStatus(Request $request, int $id): JsonResponse
    {
        $admin = $this->resolveAdmin($request);
        if (!$admin) return response()->json(['message' => 'Unauthorized admin'], 401);

        $request->validate([
            'status' => 'required|in:pending,confirmed,processing,shipped,delivered,cancelled,refunded',
            'note' => 'nullable|string',
        ]);

        $order = Order::findOrFail($id);
        $fromStatus = $order->status;
        $order->status = $request->status;

        if ($request->status === 'shipped' && !$order->shipped_at) $order->shipped_at = now();
        if ($request->status === 'delivered' && !$order->delivered_at) $order->delivered_at = now();
        if ($request->status === 'confirmed' && !$order->confirmed_at) $order->confirmed_at = now();
        $order->save();

        OrderStatusHistory::create([
            'order_id' => $order->id,
            'from_status' => $fromStatus,
            'to_status' => $request->status,
            'note' => $request->note ?? 'Status updated by Studio Administrator.',
            'admin_user_id' => $admin->id,
        ]);

        return response()->json(['success' => true, 'order' => $order->load(['items', 'statusHistories']), 'message' => 'Order status updated.']);
    }

    public function updateOrderTracking(Request $request, int $id): JsonResponse
    {
        $admin = $this->resolveAdmin($request);
        if (!$admin) return response()->json(['message' => 'Unauthorized admin'], 401);

        $request->validate([
            'shipping_carrier' => 'required|string',
            'tracking_number' => 'required|string',
            'tracking_url' => 'nullable|url',
        ]);

        $order = Order::findOrFail($id);
        $order->update([
            'shipping_carrier' => $request->shipping_carrier,
            'tracking_number' => $request->tracking_number,
            'tracking_url' => $request->tracking_url,
            'status' => $order->status === 'pending' ? 'shipped' : $order->status,
            'shipped_at' => $order->shipped_at ?? now(),
        ]);

        return response()->json(['success' => true, 'order' => $order, 'message' => 'Carrier tracking saved.']);
    }

    // Customers
    public function getCustomers(Request $request): JsonResponse
    {
        $admin = $this->resolveAdmin($request);
        if (!$admin) return response()->json(['message' => 'Unauthorized admin'], 401);

        $customers = User::withCount('orders')
            ->with(['addresses'])
            ->latest()
            ->get();

        return response()->json(['success' => true, 'customers' => $customers]);
    }

    public function toggleCustomerActive(Request $request, int $id): JsonResponse
    {
        $admin = $this->resolveAdmin($request);
        if (!$admin) return response()->json(['message' => 'Unauthorized admin'], 401);

        $user = User::findOrFail($id);
        $user->is_active = !$user->is_active;
        $user->save();

        return response()->json(['success' => true, 'is_active' => $user->is_active]);
    }

    // Coupons
    public function getCoupons(Request $request): JsonResponse
    {
        $admin = $this->resolveAdmin($request);
        if (!$admin) return response()->json(['message' => 'Unauthorized admin'], 401);

        $coupons = Coupon::latest()->get();
        return response()->json(['success' => true, 'coupons' => $coupons]);
    }

    public function storeCoupon(Request $request): JsonResponse
    {
        $admin = $this->resolveAdmin($request);
        if (!$admin) return response()->json(['message' => 'Unauthorized admin'], 401);

        $validated = $request->validate([
            'code' => 'required|string|unique:coupons,code',
            'type' => 'required|in:percent,fixed',
            'value' => 'required|numeric|min:1',
            'min_order_value' => 'nullable|numeric',
            'max_discount' => 'nullable|numeric',
            'usage_limit' => 'nullable|integer',
            'is_active' => 'boolean',
        ]);

        $validated['code'] = strtoupper(trim($validated['code']));
        $coupon = Coupon::create($validated);

        return response()->json(['success' => true, 'coupon' => $coupon, 'message' => 'Coupon created!']);
    }

    public function deleteCoupon(Request $request, int $id): JsonResponse
    {
        $admin = $this->resolveAdmin($request);
        if (!$admin) return response()->json(['message' => 'Unauthorized admin'], 401);

        Coupon::findOrFail($id)->delete();
        return response()->json(['success' => true, 'message' => 'Coupon deleted.']);
    }

    // Reviews
    public function getReviews(Request $request): JsonResponse
    {
        $admin = $this->resolveAdmin($request);
        if (!$admin) return response()->json(['message' => 'Unauthorized admin'], 401);

        $reviews = Review::with(['product', 'user'])->latest()->get();
        return response()->json(['success' => true, 'reviews' => $reviews]);
    }

    public function toggleReviewApproved(Request $request, int $id): JsonResponse
    {
        $admin = $this->resolveAdmin($request);
        if (!$admin) return response()->json(['message' => 'Unauthorized admin'], 401);

        $review = Review::findOrFail($id);
        $review->is_approved = !$review->is_approved;
        $review->save();

        return response()->json(['success' => true, 'is_approved' => $review->is_approved]);
    }

    public function replyReview(Request $request, int $id): JsonResponse
    {
        $admin = $this->resolveAdmin($request);
        if (!$admin) return response()->json(['message' => 'Unauthorized admin'], 401);

        $review = Review::findOrFail($id);
        $review->admin_reply = $request->input('admin_reply');
        $review->admin_replied_at = now();
        $review->save();

        return response()->json(['success' => true, 'review' => $review, 'message' => 'Reply posted.']);
    }

    public function deleteReview(Request $request, int $id): JsonResponse
    {
        $admin = $this->resolveAdmin($request);
        if (!$admin) return response()->json(['message' => 'Unauthorized admin'], 401);

        Review::findOrFail($id)->delete();
        return response()->json(['success' => true, 'message' => 'Review deleted.']);
    }

    // Custom Orders (Commissions)
    public function getCustomOrders(Request $request): JsonResponse
    {
        $admin = $this->resolveAdmin($request);
        if (!$admin) return response()->json(['message' => 'Unauthorized admin'], 401);

        $customOrders = CustomOrderRequest::latest()->get();
        return response()->json(['success' => true, 'customOrders' => $customOrders]);
    }

    public function updateCustomOrder(Request $request, int $id): JsonResponse
    {
        $admin = $this->resolveAdmin($request);
        if (!$admin) return response()->json(['message' => 'Unauthorized admin'], 401);

        $cor = CustomOrderRequest::findOrFail($id);
        $cor->update($request->only('status', 'quoted_price', 'admin_notes'));

        return response()->json(['success' => true, 'customOrder' => $cor, 'message' => 'Commission updated.']);
    }

    // Series & Categories
    public function getSeries(Request $request): JsonResponse
    {
        $admin = $this->resolveAdmin($request);
        if (!$admin) return response()->json(['message' => 'Unauthorized admin'], 401);

        $series = Series::withCount('products')->orderBy('sort_order')->get();
        return response()->json(['success' => true, 'series' => $series]);
    }

    public function storeSeries(Request $request): JsonResponse
    {
        $admin = $this->resolveAdmin($request);
        if (!$admin) return response()->json(['message' => 'Unauthorized admin'], 401);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'accent_color' => 'required|string',
            'description' => 'nullable|string',
            'is_active' => 'boolean',
        ]);

        $series = Series::create($validated);
        return response()->json(['success' => true, 'series' => $series, 'message' => 'Series created!']);
    }

    public function deleteSeries(Request $request, int $id): JsonResponse
    {
        $admin = $this->resolveAdmin($request);
        if (!$admin) return response()->json(['message' => 'Unauthorized admin'], 401);

        Series::findOrFail($id)->delete();
        return response()->json(['success' => true, 'message' => 'Series deleted.']);
    }

    public function getCategories(Request $request): JsonResponse
    {
        $admin = $this->resolveAdmin($request);
        if (!$admin) return response()->json(['message' => 'Unauthorized admin'], 401);

        $categories = Category::withCount('products')->orderBy('sort_order')->get();
        return response()->json(['success' => true, 'categories' => $categories]);
    }

    public function storeCategory(Request $request): JsonResponse
    {
        $admin = $this->resolveAdmin($request);
        if (!$admin) return response()->json(['message' => 'Unauthorized admin'], 401);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'is_active' => 'boolean',
        ]);

        $category = Category::create($validated);
        return response()->json(['success' => true, 'category' => $category, 'message' => 'Category created!']);
    }

    public function deleteCategory(Request $request, int $id): JsonResponse
    {
        $admin = $this->resolveAdmin($request);
        if (!$admin) return response()->json(['message' => 'Unauthorized admin'], 401);

        Category::findOrFail($id)->delete();
        return response()->json(['success' => true, 'message' => 'Category deleted.']);
    }

    // Settings
    public function getSettings(Request $request): JsonResponse
    {
        $admin = $this->resolveAdmin($request);
        if (!$admin) return response()->json(['message' => 'Unauthorized admin'], 401);

        $settings = [
            'store_name' => $this->settingService->get('store_name', 'ProtoKeyLabs'),
            'store_tagline' => $this->settingService->get('store_tagline', 'Handcrafted 3D Printed & Hand-Painted Anime Collectibles'),
            'support_email' => $this->settingService->get('support_email', 'orders@protokeylab.com'),
            'studio_origin' => $this->settingService->get('studio_origin', 'Kanpur, Uttar Pradesh, India'),
            'free_shipping_threshold' => (float) $this->settingService->get('free_shipping_threshold', 75.0),
            'shipping_fee_standard' => (float) $this->settingService->get('shipping_fee_standard', 9.99),
            'shipping_fee_express' => (float) $this->settingService->get('shipping_fee_express', 24.99),
            'cod_enabled' => (bool) $this->settingService->get('cod_enabled', true),
            'cod_charge' => (float) $this->settingService->get('cod_charge', 2.0),
            'razorpay_key_id' => $this->settingService->get('razorpay_key_id', 'rzp_test_TgKwFlPl4NIiml'),
            'razorpay_key_secret' => $this->settingService->get('razorpay_key_secret', 'mBKp36T1i1YaJKKlDYwS6nlS'),
            'cloudinary_cloud_name' => $this->settingService->get('cloudinary_cloud_name', env('CLOUDINARY_CLOUD_NAME', '')),
            'cloudinary_api_key' => $this->settingService->get('cloudinary_api_key', env('CLOUDINARY_API_KEY', '')),
            'cloudinary_api_secret' => $this->settingService->get('cloudinary_api_secret', env('CLOUDINARY_API_SECRET', '')),
            'cloudinary_upload_preset' => $this->settingService->get('cloudinary_upload_preset', env('CLOUDINARY_UPLOAD_PRESET', '')),
            'instagram_url' => $this->settingService->get('instagram_url', 'https://instagram.com/protokeylabs'),
            'etsy_url' => $this->settingService->get('etsy_url', 'https://etsy.com/shop/ProtoKeyLabs'),
            'google_client_id' => $this->settingService->get('google_client_id', env('GOOGLE_CLIENT_ID', '')),
            'google_client_secret' => $this->settingService->get('google_client_secret', env('GOOGLE_CLIENT_SECRET', '')),
        ];

        return response()->json(['success' => true, 'settings' => $settings]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $admin = $this->resolveAdmin($request);
        if (!$admin) return response()->json(['message' => 'Unauthorized admin'], 401);

        foreach ($request->all() as $key => $val) {
            if ($val === null) continue;
            // Never overwrite secrets with placeholder asterisks
            if (is_string($val) && (str_starts_with($val, '***') || $val === '**********')) {
                continue;
            }
            $this->settingService->set($key, is_string($val) ? trim($val) : $val, 'general', false);
        }

        return response()->json(['success' => true, 'message' => 'Studio settings saved successfully.']);
    }

    protected function resolveAdmin(Request $request): ?AdminUser
    {
        $token = $request->bearerToken() ?? $request->header('X-Admin-Token');
        if ($token) {
            $admin = AdminUser::where('remember_token', $token)->first();
            if ($admin) return $admin;
        }

        // Fallback demo admin for local testing if requested
        if ($request->header('X-Demo-Admin') === 'true') {
            return AdminUser::first();
        }

        return null;
    }
}
