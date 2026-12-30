<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\CheckoutRequest;
use App\Http\Requests\ContactRequest;
use App\Http\Requests\CustomOrderRequestForm;
use App\Http\Resources\CategoryResource;
use App\Http\Resources\OrderResource;
use App\Http\Resources\ProductResource;
use App\Http\Resources\SeriesResource;
use App\Jobs\IncrementProductViewJob;
use App\Support\CatalogCache;
use App\Mail\ContactMessageMail;
use App\Mail\CustomOrderUpdatedMail;
use App\Models\Category;
use App\Models\Collection;
use App\Models\ContactMessage;
use App\Models\CustomOrderRequest;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\Product;
use App\Models\Series;
use App\Models\User;
use App\Services\CaptchaService;
use App\Services\CloudinaryService;
use App\Services\CollectionResolverService;
use App\Services\CouponService;
use App\Services\GoogleAuthService;
use App\Services\HomeSectionService;
use App\Services\NotificationService;
use App\Services\OrderService;
use App\Services\ProductFilterService;
use App\Services\RazorpayPaymentService;
use App\Services\SeoSettingsService;
use App\Services\SettingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;

class StorefrontApiController extends Controller
{
    public function __construct(
        protected CouponService $couponService,
        protected OrderService $orderService,
        protected RazorpayPaymentService $razorpayService,
        protected SettingService $settingService,
        protected GoogleAuthService $googleAuthService,
        protected CloudinaryService $cloudinaryService,
        protected HomeSectionService $homeSectionService,
        protected CollectionResolverService $collectionResolver,
        protected CaptchaService $captchaService,
        protected NotificationService $notificationService,
        protected ProductFilterService $productFilterService,
        protected SeoSettingsService $seoSettingsService
    ) {}

    public function home(): JsonResponse
    {
        $payload = Cache::flexible(CatalogCache::key('home'), [60, 300], function () {
            $this->settingService->preload([
                'free_shipping_threshold',
                'cod_enabled',
                'store_name',
                'home_short_video_enabled',
                'home_short_video_url',
                'home_short_video_poster',
                'home_short_video_title',
                'home_short_video_cta_label',
                'home_short_video_cta_href',
                'home_short_video_delay_ms',
                'watermark_enabled',
                'watermark_logo_public_id',
                'watermark_opacity',
                'watermark_position',
                'watermark_scale_pct',
            ]);
            $home = $this->homeSectionService->buildHomePayload();

            $rawVideoUrl = trim((string) $this->settingService->get('home_short_video_url', ''));
            $rawPosterUrl = trim((string) $this->settingService->get('home_short_video_poster', ''));
            $videoUrl = $rawVideoUrl !== '' ? $this->cloudinaryService->applyWatermarkToUrl($rawVideoUrl) : null;
            $posterUrl = $rawPosterUrl !== '' ? $this->cloudinaryService->applyWatermarkToUrl($rawPosterUrl) : null;

            return [
                'success' => true,
                'banners' => $home['banners'],
                'sections' => $home['sections'],
                'featuredProducts' => $home['featuredProducts'],
                'seriesList' => $home['seriesList'],
                'settings' => [
                    'free_shipping_threshold' => (float) $this->settingService->get('free_shipping_threshold', 75.0),
                    'cod_enabled' => (bool) $this->settingService->get('cod_enabled', true),
                    'online_payment_enabled' => $this->razorpayService->isOnlineEnabled(),
                    'currency' => $this->razorpayService->getCurrency(),
                    'store_name' => $this->settingService->get('store_name', 'ProtoKeyLabs'),
                    'google_configured' => $this->googleAuthService->isConfigured(),
                    'short_video' => [
                        'enabled' => filter_var($this->settingService->get('home_short_video_enabled', false), FILTER_VALIDATE_BOOLEAN)
                            && $videoUrl !== null,
                        'url' => $videoUrl,
                        'poster' => $posterUrl,
                        'title' => trim((string) $this->settingService->get('home_short_video_title', 'Inside ProtoKeyLabs')) ?: 'Inside ProtoKeyLabs',
                        'cta_label' => trim((string) $this->settingService->get('home_short_video_cta_label', '')) ?: null,
                        'cta_href' => trim((string) $this->settingService->get('home_short_video_cta_href', '/shop')) ?: '/shop',
                        'delay_ms' => max(3000, min(15000, (int) $this->settingService->get('home_short_video_delay_ms', 5500))),
                    ],
                    'seo' => $this->seoSettingsService->getPublicPayload(),
                ],
            ];
        });

        return response()->json($payload);
    }

    public function products(Request $request): JsonResponse
    {
        $filters = $this->productFilterService->normalizeFilters($request);
        $filterKey = md5(json_encode($filters));

        $payload = Cache::flexible(CatalogCache::key('products', $filterKey), [30, 120], function () use ($filters) {
            return $this->productFilterService->filterAndBuildFacets($filters);
        });

        return response()->json($payload);
    }

    public function product(string $slug): JsonResponse
    {
        $payload = Cache::flexible(CatalogCache::key('product', $slug), [60, 300], function () use ($slug) {
            $product = Product::with([
                'series',
                'category',
                'brand',
                'images',
                'tags',
                'reviews' => fn ($q) => $q->where('is_approved', true)->latest()->with('user:id,name,avatar'),
                'variations',
                'attributeValues.attribute',
            ])
                ->where('slug', $slug)
                ->active()
                ->firstOrFail();

            $relatedProducts = Product::with(['series', 'primaryImage', 'images', 'variations'])
                ->active()
                ->where('id', '!=', $product->id)
                ->when($product->series_id, fn ($q) => $q->where('series_id', $product->series_id))
                ->take(4)
                ->get();

            return [
                'success' => true,
                'product' => (new ProductResource($product))->resolve(),
                'relatedProducts' => ProductResource::collection($relatedProducts)->resolve(),
                'default_materials_and_finish' => $this->settingService->get(
                    'materials_and_finish',
                    '<ul><li>Sculpted at 8K UV Resin precision to eliminate visible layer stepping.</li><li>Hand-airbrushed with high-pigment acrylic lacquers and UV-resistant top coat.</li><li>Base features embedded magnetic keyways for effortless assembly without glue.</li></ul>'
                ),
            ];
        });

        return response()->json($payload);
    }

    public function recordView(string $slug): JsonResponse
    {
        IncrementProductViewJob::dispatch($slug);

        return response()->json(['success' => true]);
    }

    public function series(): JsonResponse
    {
        $payload = Cache::flexible(CatalogCache::key('series'), [300, 900], function () {
            $series = Series::withCount(['products' => fn ($q) => $q->active()])
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->get();

            return ['success' => true, 'series' => SeriesResource::collection($series)->resolve()];
        });

        return response()->json($payload);
    }

    public function categories(): JsonResponse
    {
        $payload = Cache::flexible(CatalogCache::key('categories'), [300, 900], function () {
            $categories = Category::where('is_active', true)->orderBy('sort_order')->get();

            return ['success' => true, 'categories' => CategoryResource::collection($categories)->resolve()];
        });

        return response()->json($payload);
    }

    public function collection(Request $request, string $slug): JsonResponse
    {
        $cacheKey = CatalogCache::key(
            'collection:' . $slug,
            md5(json_encode([
                'q' => $request->input('q'),
                'series' => $request->input('series'),
                'category' => $request->input('category'),
                'max_price' => $request->input('max_price'),
                'in_stock' => $request->boolean('in_stock'),
                'on_sale' => $request->boolean('on_sale'),
                'sort' => $request->input('sort', 'featured'),
                'page' => max(1, (int) $request->input('page', 1)),
                'per_page' => min(48, max(1, (int) $request->input('per_page', 12))),
            ]))
        );

        $payload = Cache::flexible($cacheKey, [60, 300], function () use ($request, $slug) {
            $collection = Collection::where('slug', $slug)
                ->where('is_active', true)
                ->firstOrFail();

            $paginator = $this->collectionResolver->paginateCollection($collection, $request);

            $allSeries = Series::withCount(['products' => fn ($q) => $q->active()])
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->get();

            $allCategories = Category::where('is_active', true)->orderBy('sort_order')->get();

            return [
                'success' => true,
                'collection' => [
                    'id' => $collection->id,
                    'name' => $collection->name,
                    'slug' => $collection->slug,
                    'description' => $collection->description,
                    'cover_image' => $this->cloudinaryService->applyWatermarkToUrl($collection->cover_image),
                    'type' => $collection->type,
                    'rule' => $collection->rule,
                ],
                'products' => [
                    'data' => ProductResource::collection($paginator->items())->resolve(),
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
                'series' => SeriesResource::collection($allSeries)->resolve(),
                'categories' => CategoryResource::collection($allCategories)->resolve(),
            ];
        });

        return response()->json($payload);
    }

    public function validateCoupon(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:64'],
            'subtotal' => ['required', 'numeric', 'min:0'],
            'email' => ['nullable', 'email', 'max:255'],
        ]);

        $user = $this->resolveAuthenticatedCustomer($request);
        $res = $this->couponService->validateCoupon(
            $validated['code'],
            (float) $validated['subtotal'],
            $user,
            $validated['email'] ?? null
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

    public function quote(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:20'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.variation_id' => ['nullable', 'integer', 'exists:product_variations,id'],
            'items.*.qty' => ['required', 'integer', 'min:1', 'max:10'],
            'shipping_method' => ['nullable', 'in:standard,express'],
            'payment_method' => ['nullable', 'in:razorpay,cod'],
            'shipping_country' => ['nullable', 'string', 'max:100'],
            'shipping_country_code' => ['nullable', 'string', 'size:2'],
            'shipping_state' => ['nullable', 'string', 'max:100'],
            'display_currency' => ['nullable', 'string', 'size:3'],
            'coupon_code' => ['nullable', 'string', 'max:64'],
            'email' => ['nullable', 'email', 'max:255'],
            'shipping_email' => ['nullable', 'email', 'max:255'],
        ]);

        $user = $this->resolveAuthenticatedCustomer($request);
        $quote = $this->orderService->quoteOrder($validated, $user);

        return response()->json([
            'success' => true,
            'quote' => $quote,
        ]);
    }

    public function checkout(CheckoutRequest $request): JsonResponse
    {
        $user = $this->resolveAuthenticatedCustomer($request);
        if (!$user) {
            $this->captchaService->verifyOrFail(
                $request->input('captcha_id'),
                $request->input('captcha_code'),
                'captcha_code',
                $request->input('captcha_token')
            );
        }
        $validated = $request->validated();

        if ($validated['payment_method'] === 'razorpay') {
            $openQuery = Order::where('status', 'pending')
                ->where('payment_status', 'pending')
                ->where('payment_method', 'razorpay')
                ->where('created_at', '>=', now()->subMinutes(30));

            if ($user) {
                $openCount = (clone $openQuery)->where('user_id', $user->id)->count();
            } else {
                $guestEmail = strtolower(trim((string) ($validated['shipping_email'] ?? $validated['email'] ?? '')));
                $openCount = $guestEmail !== ''
                    ? (clone $openQuery)->whereRaw('LOWER(guest_email) = ?', [$guestEmail])->count()
                    : 0;
            }

            if ($openCount >= 3) {
                return response()->json([
                    'success' => false,
                    'message' => 'Too many unpaid pending orders. Complete or cancel an existing order first.',
                ], 429);
            }
        }

        $order = $this->orderService->createOrder($validated, $user);

        if ($order->payment_method === 'cod') {
            $signedLookupUrl = $user
                ? null
                : URL::temporarySignedRoute('api.orders.guest', now()->addHours(48), ['orderNumber' => $order->order_number]);

            return response()->json([
                'success' => true,
                'order' => new OrderResource($order->load(['items', 'statusHistories'])),
                'order_number' => $order->order_number,
                'guest_order_url' => $signedLookupUrl,
                'payment_type' => 'cod',
            ]);
        }

        try {
            $charge = $this->orderService->prepareRazorpayCharge($order);
            $razorpayOrderId = $this->razorpayService->createRazorpayOrder(
                $charge['amount'],
                $order->order_number,
                $charge['currency'],
                $charge['amount_subunits']
            );
            $order->razorpay_order_id = $razorpayOrderId;
            $order->save();
        } catch (\Throwable $e) {
            $this->orderService->cancelOrder($order, $user, 'Payment gateway initialization failed.');

            return response()->json([
                'success' => false,
                'message' => 'Online payment gateway is unavailable. Order has not been placed.',
            ], 503);
        }

        $signedLookupUrl = $user
            ? null
            : URL::temporarySignedRoute('api.orders.guest', now()->addHours(48), ['orderNumber' => $order->order_number]);

        return response()->json([
            'success' => true,
            'order' => new OrderResource($order->load(['items', 'statusHistories'])),
            'order_number' => $order->order_number,
            'guest_order_url' => $signedLookupUrl,
            'payment_type' => 'razorpay',
            'razorpay_order_id' => $razorpayOrderId,
            'razorpay_key' => $this->razorpayService->getKeyId(),
            'currency' => $charge['currency'],
            'amount' => $charge['amount_subunits'],
            'gateway_currency' => $charge['currency'],
            'gateway_amount' => $charge['amount'],
            'gateway_fx_rate' => $charge['fx_rate'],
        ]);
    }

    public function verifyPayment(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'order_number' => ['required', 'string', 'max:64'],
            'razorpay_order_id' => ['required', 'string', 'max:128'],
            'razorpay_payment_id' => ['required', 'string', 'max:128'],
            'razorpay_signature' => ['required', 'string', 'max:256'],
        ]);

        $order = Order::where('razorpay_order_id', $validated['razorpay_order_id'])->first();

        if (!$order || !hash_equals($order->order_number, $validated['order_number'])) {
            return response()->json([
                'success' => false,
                'message' => 'Order and payment reference mismatch.',
            ], 422);
        }

        if ($order->payment_status === 'paid' && !in_array($order->status, ['cancelled', 'refunded'], true)) {
            return response()->json([
                'success' => true,
                'message' => 'Payment already verified.',
                'order' => new OrderResource($order->load(['items', 'statusHistories'])),
            ]);
        }

        $verified = $this->razorpayService->verifyPaymentSignature(
            $order->razorpay_order_id,
            $validated['razorpay_payment_id'],
            $validated['razorpay_signature']
        );

        if (!$verified) {
            return response()->json([
                'success' => false,
                'message' => 'Payment signature verification failed.',
            ], 400);
        }

        $payment = $this->razorpayService->fetchPayment($validated['razorpay_payment_id']);
        $expected = $this->orderService->resolveExpectedGatewayCharge($order);

        if (
            !$payment
            || ($payment['order_id'] ?? null) !== $order->razorpay_order_id
            || (int) ($payment['amount'] ?? -1) !== $expected['amount_subunits']
            || strtoupper((string) ($payment['currency'] ?? '')) !== $expected['currency']
            || ($payment['status'] ?? '') !== 'captured'
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Payment details could not be verified with gateway.',
            ], 422);
        }

        $result = $this->orderService->applyVerifiedPayment(
            orderId: $order->id,
            paymentId: $validated['razorpay_payment_id'],
            signature: $validated['razorpay_signature'],
            amountPaise: (int) $payment['amount'],
            currency: (string) $payment['currency'],
            note: 'Online payment verified via Razorpay.'
        );

        /** @var Order $updatedOrder */
        $updatedOrder = $result['order']->load(['items', 'statusHistories']);

        if ($result['outcome'] === 'invalid_state') {
            return response()->json([
                'success' => false,
                'message' => 'This order is not in a payable state.',
            ], 409);
        }

        if ($result['outcome'] === 'late_payment_refunded') {
            return response()->json([
                'success' => false,
                'message' => 'Your order had already expired or been cancelled. Your payment has been automatically refunded.',
                'order' => new OrderResource($updatedOrder),
            ], 409);
        }

        if ($result['outcome'] === 'late_payment_needs_refund') {
            return response()->json([
                'success' => false,
                'message' => 'Your order had already expired or been cancelled before payment completed. Our team has been notified to process your refund.',
                'order' => new OrderResource($updatedOrder),
            ], 409);
        }

        return response()->json([
            'success' => true,
            'message' => $result['outcome'] === 'already_paid' ? 'Payment already verified.' : 'Payment verified successfully.',
            'order' => new OrderResource($updatedOrder),
        ]);
    }

    public function guestOrder(Request $request, string $orderNumber): JsonResponse
    {
        $order = Order::with(['items', 'statusHistories'])
            ->where('order_number', $orderNumber)
            ->firstOrFail();

        return response()->json([
            'success' => true,
            'order' => new OrderResource($order),
        ]);
    }

    public function customOrder(CustomOrderRequestForm $request): JsonResponse
    {
        $this->captchaService->verifyOrFail(
            $request->input('captcha_id'),
            $request->input('captcha_code'),
            'captcha_code',
            $request->input('captcha_token')
        );

        $validated = $request->validated();
        $user = $this->resolveAuthenticatedCustomer($request);

        $imageUrls = [];
        if ($request->hasFile('reference_images')) {
            foreach (array_slice($request->file('reference_images'), 0, 5) as $file) {
                try {
                    $imageUrls[] = $this->cloudinaryService->storePrivateImageStripExif($file, 'custom-orders', 'local');
                } catch (\InvalidArgumentException $e) {
                    return response()->json([
                        'success' => false,
                        'message' => $e->getMessage(),
                    ], 422);
                }
            }
        }

        $customOrder = CustomOrderRequest::create([
            'user_id' => $user?->id,
            'name' => $validated['name'],
            'email' => $validated['email'],
            'phone' => $validated['phone'] ?? '',
            'character_name' => $validated['character_name'],
            'series_reference' => $validated['series_reference'] ?? null,
            'size_preference' => $validated['size_preference'],
            'budget_range' => $validated['budget_range'] ?? null,
            'notes' => $validated['notes'] ?? null,
            'reference_images' => $imageUrls,
            'status' => 'new',
        ]);

        $this->notificationService->notifyAdmin(
            type: 'new_commission',
            title: "New custom commission: {$customOrder->character_name}",
            message: "{$customOrder->name} requested a {$customOrder->size_preference} sculpt ({$customOrder->reference_number}).",
            link: '/admin/custom-orders',
            data: ['custom_order_id' => $customOrder->id, 'reference_number' => $customOrder->reference_number]
        );

        if (is_string($customOrder->email) && trim($customOrder->email) !== '') {
            try {
                Mail::to(trim($customOrder->email))->queue(new CustomOrderUpdatedMail($customOrder, true));
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Custom order confirmation mail failed: ' . $e->getMessage(), [
                    'custom_order_id' => $customOrder->id,
                ]);
            }
        }

        return response()->json([
            'success' => true,
            'reference_number' => $customOrder->reference_number,
            'message' => 'Commission request submitted successfully!',
        ]);
    }

    public function contact(ContactRequest $request): JsonResponse
    {
        $this->captchaService->verifyOrFail(
            $request->input('captcha_id'),
            $request->input('captcha_code'),
            'captcha_code',
            $request->input('captcha_token')
        );

        $validated = $request->validated();

        $contactMessage = ContactMessage::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'subject' => $validated['subject'],
            'message' => $validated['message'],
            'ip_address' => $request->ip(),
        ]);

        $this->notificationService->notifyAdmin(
            type: 'new_contact',
            title: "Contact message: {$contactMessage->subject}",
            message: "{$contactMessage->name} ({$contactMessage->email}) sent a contact inquiry.",
            link: '/admin/contact-messages',
            data: ['contact_message_id' => $contactMessage->id]
        );

        $recipient = trim((string) $this->settingService->get(
            'support_email',
            (string) config('mail.support_reply_to', 'protokeylabs@gmail.com')
        ));

        if ($recipient !== '') {
            try {
                Mail::to($recipient)->queue(new ContactMessageMail($contactMessage));
            } catch (\Throwable $e) {
                // Contact inquiry is persisted in contact_messages even if mail transport fails
                \Illuminate\Support\Facades\Log::warning('Contact inquiry mail dispatch failed: ' . $e->getMessage(), [
                    'contact_message_id' => $contactMessage->id,
                ]);
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Your message has been received. We will reply within 24 hours.',
        ]);
    }

    protected function resolveAuthenticatedCustomer(Request $request): ?User
    {
        $user = Auth::guard('web')->user() ?? Auth::guard('sanctum')->user();

        return ($user instanceof User && $user->is_active) ? $user : null;
    }
}
