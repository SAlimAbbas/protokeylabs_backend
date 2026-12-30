<?php

use App\Http\Controllers\Api\AdminApiController;
use App\Http\Controllers\Api\AdminHomeContentController;
use App\Http\Controllers\Api\AdminShippingController;
use App\Http\Controllers\Api\CaptchaController;
use App\Http\Controllers\Api\CustomerApiController;
use App\Http\Controllers\Api\GeoCurrencyController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\StorefrontApiController;
use App\Http\Controllers\RazorpayWebhookController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| REST API Routes — ProtoKeyLabs API
|--------------------------------------------------------------------------
*/

// Public Storefront Endpoints (stateless: skip Sanctum stateful session/CSRF cookies on CDN-cacheable catalog reads)
Route::middleware(['throttle:public-read', 'cache.headers.mode:public'])
    ->withoutMiddleware([\Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful::class])
    ->group(function () {
        Route::get('/home', [StorefrontApiController::class, 'home']);
        Route::get('/products/{slug}', [StorefrontApiController::class, 'product']);
        Route::get('/collections/{slug}', [StorefrontApiController::class, 'collection']);
        Route::get('/series', [StorefrontApiController::class, 'series']);
        Route::get('/categories', [StorefrontApiController::class, 'categories']);
    });

Route::get('/products', [StorefrontApiController::class, 'products'])
    ->middleware(['throttle:search', 'cache.headers.mode:public'])
    ->withoutMiddleware([\Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful::class]);

// Public stateless geo & currency endpoints (cached, no cookies)
Route::middleware(['throttle:geo', 'cache.headers.mode:public'])
    ->withoutMiddleware([\Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful::class])
    ->group(function () {
        Route::get('/geo/countries', [GeoCurrencyController::class, 'countries']);
        Route::get('/shipping/countries', [GeoCurrencyController::class, 'shippingCountries']);
        Route::get('/geo/countries/{iso2}/states', [GeoCurrencyController::class, 'states']);
        Route::get('/currency/rates', [GeoCurrencyController::class, 'rates']);
    });

Route::get('/geo/detect', [GeoCurrencyController::class, 'detect'])
    ->middleware(['throttle:geo', 'cache.headers.mode:private'])
    ->withoutMiddleware([\Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful::class]);

Route::prefix('captcha')
    ->middleware(['throttle:search', 'cache.headers.mode:private'])
    ->withoutMiddleware([\Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful::class])
    ->group(function () {
        Route::get('/challenge', [CaptchaController::class, 'challenge']);
        Route::post('/verify', [CaptchaController::class, 'verify']);
    });

Route::post('/products/{slug}/view', [StorefrontApiController::class, 'recordView'])
    ->middleware('throttle:public-read');

Route::middleware('cache.headers.mode:private')->group(function () {
    Route::post('/coupons/validate', [StorefrontApiController::class, 'validateCoupon'])
        ->middleware('throttle:coupon');

    Route::post('/checkout/quote', [StorefrontApiController::class, 'quote'])
        ->middleware('throttle:checkout-quote');

    Route::post('/checkout', [StorefrontApiController::class, 'checkout'])
        ->middleware('throttle:checkout');

    Route::post('/payment/verify', [StorefrontApiController::class, 'verifyPayment'])
        ->middleware('throttle:payment-verify');

    Route::get('/orders/guest/{orderNumber}', [StorefrontApiController::class, 'guestOrder'])
        ->middleware(['signed', 'throttle:public-read'])
        ->name('api.orders.guest');
});

Route::middleware(['throttle:forms', 'honeypot', 'turnstile'])->group(function () {
    Route::post('/custom-orders', [StorefrontApiController::class, 'customOrder']);
    Route::post('/contact', [StorefrontApiController::class, 'contact']);
});

// Razorpay Webhook (signature verified inside controller)
Route::post('/webhooks/razorpay', [RazorpayWebhookController::class, 'handle'])
    ->middleware('throttle:webhook')
    ->name('api.webhook.razorpay');

// Customer Auth & Account Endpoints
Route::middleware('cache.headers.mode:private')->prefix('auth')->group(function () {
    Route::post('/register', [CustomerApiController::class, 'register'])->middleware(['throttle:register', 'honeypot', 'turnstile']);
    Route::post('/login', [CustomerApiController::class, 'login'])->middleware('throttle:login');

    Route::post('/forgot-password', [CustomerApiController::class, 'forgotPassword'])->middleware(['throttle:password', 'honeypot', 'turnstile']);
    Route::post('/reset-password', [CustomerApiController::class, 'resetPassword'])->middleware('throttle:password');

    Route::get('/email/verify/{id}/{hash}', [CustomerApiController::class, 'verifyEmail'])
        ->middleware(['signed', 'throttle:account'])
        ->name('verification.verify');

    Route::middleware(['customer.auth', 'throttle:account'])->group(function () {
        Route::post('/logout', [CustomerApiController::class, 'logout']);
        Route::get('/me', [CustomerApiController::class, 'me']);
        Route::post('/email/verification-notification', [CustomerApiController::class, 'resendVerificationEmail']);
    });

    // Google OAuth Endpoints
    Route::middleware('throttle:login')->group(function () {
        Route::get('/google/url', [CustomerApiController::class, 'getGoogleAuthUrl']);
        Route::get('/google/redirect', [CustomerApiController::class, 'googleRedirect']);
        Route::get('/google/callback', [CustomerApiController::class, 'googleCallback']);
        Route::post('/google/exchange', [CustomerApiController::class, 'exchangeGoogleCode']);
        Route::post('/google', [CustomerApiController::class, 'googleVerify']);
        Route::get('/google', [CustomerApiController::class, 'googleRedirect']);
    });
});

Route::middleware(['customer.auth', 'throttle:account', 'cache.headers.mode:private'])->prefix('account')->group(function () {
    Route::get('/orders', [CustomerApiController::class, 'orders']);
    Route::get('/orders/{orderNumber}', [CustomerApiController::class, 'order']);
    Route::post('/orders/{orderNumber}/cancel', [CustomerApiController::class, 'cancelOrder']);
    Route::get('/orders/{orderNumber}/invoice', [CustomerApiController::class, 'invoice']);

    Route::get('/cart', [CustomerApiController::class, 'getCart']);
    Route::post('/cart/sync', [CustomerApiController::class, 'syncCart']);
    Route::post('/cart/add', [CustomerApiController::class, 'addToCart']);
    Route::put('/cart/{id}', [CustomerApiController::class, 'updateCartQty']);
    Route::delete('/cart/{id}', [CustomerApiController::class, 'removeFromCart']);
    Route::delete('/cart', [CustomerApiController::class, 'clearCart']);

    Route::get('/wishlist', [CustomerApiController::class, 'wishlist']);
    Route::post('/wishlist/toggle', [CustomerApiController::class, 'toggleWishlist']);
    Route::post('/wishlist/sync', [CustomerApiController::class, 'syncWishlist']);

    Route::put('/profile', [CustomerApiController::class, 'updateProfile']);
    Route::put('/password', [CustomerApiController::class, 'changePassword']);

    Route::get('/addresses', [CustomerApiController::class, 'addresses']);
    Route::post('/addresses', [CustomerApiController::class, 'storeAddress']);
    Route::delete('/addresses/{id}', [CustomerApiController::class, 'deleteAddress']);
    Route::patch('/addresses/{id}/default', [CustomerApiController::class, 'setDefaultAddress']);

    Route::get('/notifications', [NotificationController::class, 'customerIndex']);
    Route::post('/notifications/read-all', [NotificationController::class, 'customerMarkAllRead']);
    Route::post('/notifications/{id}/read', [NotificationController::class, 'customerMarkRead'])->whereNumber('id');
});

Route::get('/products/{productId}/review-eligibility', [CustomerApiController::class, 'reviewEligibility'])
    ->middleware(['customer.auth', 'throttle:account', 'cache.headers.mode:private'])
    ->whereNumber('productId');

Route::post('/products/{productId}/reviews', [CustomerApiController::class, 'submitReview'])
    ->middleware(['customer.auth', 'throttle:review']);

Route::get('/reviews/{id}/image', [CustomerApiController::class, 'getReviewImage'])
    ->middleware(['throttle:search'])
    ->whereNumber('id');

// React Admin Panel Endpoints
Route::middleware('cache.headers.mode:private')->prefix('admin')->group(function () {
    Route::post('/auth/login', [AdminApiController::class, 'login'])->middleware('throttle:admin-login');
    Route::post('/auth/mfa/verify', [AdminApiController::class, 'verifyMfa'])->middleware('throttle:admin-login');

    Route::middleware(['admin.auth', 'throttle:admin'])->group(function () {
        Route::get('/auth/me', [AdminApiController::class, 'me']);
        Route::post('/auth/logout', [AdminApiController::class, 'logout']);
        Route::post('/auth/mfa/setup', [AdminApiController::class, 'mfaSetup']);
        Route::post('/auth/mfa/enable', [AdminApiController::class, 'mfaEnable']);
        Route::post('/auth/mfa/disable', [AdminApiController::class, 'mfaDisable']);

        Route::get('/stats', [AdminApiController::class, 'stats']);
        Route::post('/media/upload', [AdminApiController::class, 'uploadMedia']);
        Route::post('/media/watermark-logo', [AdminApiController::class, 'uploadWatermarkLogo']);
        Route::post('/media/seo-asset', [AdminApiController::class, 'uploadSeoAsset']);
        Route::post('/media/short-video', [AdminApiController::class, 'uploadShortVideo']);
        Route::post('/media/cloudinary-signature', [AdminApiController::class, 'cloudinarySignature']);

        Route::get('/products', [AdminApiController::class, 'getProducts']);
        Route::post('/products', [AdminApiController::class, 'storeProduct']);
        Route::put('/products/{id}', [AdminApiController::class, 'updateProduct']);
        Route::delete('/products/{id}', [AdminApiController::class, 'deleteProduct']);

        Route::get('/orders', [AdminApiController::class, 'getOrders']);
        Route::put('/orders/{id}/status', [AdminApiController::class, 'updateOrderStatus']);
        Route::post('/orders/{id}/refund-retry', [AdminApiController::class, 'retryOrderRefund']);
        Route::put('/orders/{id}/tracking', [AdminApiController::class, 'updateOrderTracking']);

        Route::get('/customers', [AdminApiController::class, 'getCustomers']);
        Route::patch('/customers/{id}/toggle-active', [AdminApiController::class, 'toggleCustomerActive']);

        Route::get('/coupons', [AdminApiController::class, 'getCoupons']);
        Route::post('/coupons', [AdminApiController::class, 'storeCoupon']);
        Route::delete('/coupons/{id}', [AdminApiController::class, 'deleteCoupon']);

        Route::get('/reviews', [AdminApiController::class, 'getReviews']);
        Route::post('/reviews', [AdminApiController::class, 'storeReview']);
        Route::patch('/reviews/{id}/toggle-approved', [AdminApiController::class, 'toggleReviewApproved']);
        Route::post('/reviews/{id}/reply', [AdminApiController::class, 'replyReview']);
        Route::delete('/reviews/{id}', [AdminApiController::class, 'deleteReview']);

        Route::get('/custom-orders', [AdminApiController::class, 'getCustomOrders']);
        Route::put('/custom-orders/{id}', [AdminApiController::class, 'updateCustomOrder']);
        Route::get('/custom-orders/{id}/attachments/{index}', [AdminApiController::class, 'getCustomOrderAttachment'])
            ->whereNumber('id')
            ->whereNumber('index');

        Route::get('/contact-messages', [AdminApiController::class, 'getContactMessages']);
        Route::patch('/contact-messages/{id}/read', [AdminApiController::class, 'markContactMessageRead'])->whereNumber('id');
        Route::delete('/contact-messages/{id}', [AdminApiController::class, 'deleteContactMessage'])->whereNumber('id');

        Route::get('/notifications', [NotificationController::class, 'adminIndex']);
        Route::post('/notifications/read-all', [NotificationController::class, 'adminMarkAllRead']);
        Route::post('/notifications/{id}/read', [NotificationController::class, 'adminMarkRead'])->whereNumber('id');

        Route::get('/series', [AdminApiController::class, 'getSeries']);
        Route::post('/series', [AdminApiController::class, 'storeSeries']);
        Route::put('/series/{id}', [AdminApiController::class, 'updateSeries'])->whereNumber('id');
        Route::delete('/series/{id}', [AdminApiController::class, 'deleteSeries'])->whereNumber('id');

        Route::get('/categories', [AdminApiController::class, 'getCategories']);
        Route::post('/categories', [AdminApiController::class, 'storeCategory']);
        Route::delete('/categories/{id}', [AdminApiController::class, 'deleteCategory']);

        Route::get('/settings', [AdminApiController::class, 'getSettings']);
        Route::post('/settings', [AdminApiController::class, 'updateSettings']);

        // Homepage Customization: Banners, Collections, Sections & FAQs
        Route::get('/banners', [AdminHomeContentController::class, 'getBanners']);
        Route::post('/banners/upload', [AdminHomeContentController::class, 'uploadBannerImage']);
        Route::post('/banners', [AdminHomeContentController::class, 'storeBanner']);
        Route::post('/banners/reorder', [AdminHomeContentController::class, 'reorderBanners']);
        Route::put('/banners/{id}', [AdminHomeContentController::class, 'updateBanner'])->whereNumber('id');
        Route::delete('/banners/{id}', [AdminHomeContentController::class, 'deleteBanner'])->whereNumber('id');

        Route::get('/collections', [AdminHomeContentController::class, 'getCollections']);
        Route::get('/collections/{id}', [AdminHomeContentController::class, 'showCollection'])->whereNumber('id');
        Route::post('/collections', [AdminHomeContentController::class, 'storeCollection']);
        Route::put('/collections/{id}', [AdminHomeContentController::class, 'updateCollection'])->whereNumber('id');
        Route::delete('/collections/{id}', [AdminHomeContentController::class, 'deleteCollection'])->whereNumber('id');

        Route::get('/home-sections', [AdminHomeContentController::class, 'getHomeSections']);
        Route::post('/home-sections', [AdminHomeContentController::class, 'storeHomeSection']);
        Route::post('/home-sections/reorder', [AdminHomeContentController::class, 'reorderHomeSections']);
        Route::put('/home-sections/{id}', [AdminHomeContentController::class, 'updateHomeSection'])->whereNumber('id');
        Route::delete('/home-sections/{id}', [AdminHomeContentController::class, 'deleteHomeSection'])->whereNumber('id');

        Route::get('/faqs', [AdminHomeContentController::class, 'getFaqs']);
        Route::post('/faqs', [AdminHomeContentController::class, 'storeFaq']);
        Route::put('/faqs/{id}', [AdminHomeContentController::class, 'updateFaq'])->whereNumber('id');
        Route::delete('/faqs/{id}', [AdminHomeContentController::class, 'deleteFaq'])->whereNumber('id');

        // Shipping Zones & Currency Rates
        Route::get('/shipping-zones', [AdminShippingController::class, 'index']);
        Route::post('/shipping-zones', [AdminShippingController::class, 'storeZone']);
        Route::put('/shipping-zones/{id}', [AdminShippingController::class, 'updateZone'])->whereNumber('id');
        Route::delete('/shipping-zones/{id}', [AdminShippingController::class, 'destroyZone'])->whereNumber('id');
        Route::post('/shipping-settings', [AdminShippingController::class, 'updateSettings']);
        Route::post('/currency-rates/refresh', [AdminShippingController::class, 'refreshRates']);
    });
});
