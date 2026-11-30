<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\AddressController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CartController;
use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\CustomOrderController;
use App\Http\Controllers\EmailVerificationController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\PageController;
use App\Http\Controllers\PasswordResetController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\RazorpayWebhookController;
use App\Http\Controllers\ReviewController;
use App\Http\Controllers\ShopController;
use App\Http\Controllers\WishlistController;
use App\Http\Controllers\Api\CustomerApiController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes — ProtoKeyLabs Monolith Storefront
|--------------------------------------------------------------------------
*/

// API Health & Status info
Route::get('/', function () {
    return response()->json([
        'name' => 'ProtoKeyLabs API',
        'status' => 'online',
        'version' => '1.0.0',
        'frontend_url' => 'http://localhost:3000',
        'admin_api' => 'http://localhost:8000/api/admin',
        'storefront_api' => 'http://localhost:8000/api',
    ]);
})->name('api.status');

// Cart
Route::prefix('cart')->name('cart.')->group(function () {
    Route::get('/', [CartController::class, 'index'])->name('index');
    Route::post('/add', [CartController::class, 'store'])->name('add');
    Route::patch('/update/{productId}', [CartController::class, 'update'])->name('update');
    Route::delete('/remove/{productId}', [CartController::class, 'destroy'])->name('remove');
    Route::delete('/clear', [CartController::class, 'clear'])->name('clear');
    Route::post('/coupon/apply', [CartController::class, 'applyCoupon'])->name('coupon.apply');
    Route::delete('/coupon/remove', [CartController::class, 'removeCoupon'])->name('coupon.remove');
});

// Checkout
Route::prefix('checkout')->name('checkout.')->group(function () {
    Route::get('/', [CheckoutController::class, 'index'])->name('index');
    Route::post('/', [CheckoutController::class, 'store'])->name('store');
    Route::get('/success', [CheckoutController::class, 'success'])->name('success');
    Route::post('/payment/verify', [PaymentController::class, 'verify'])->name('payment.verify');
});

// Razorpay Webhook (CSRF exempt)
Route::post('/webhooks/razorpay', [RazorpayWebhookController::class, 'handle'])->name('webhook.razorpay');

// Custom Commissions
Route::prefix('custom-order')->name('custom-order.')->group(function () {
    Route::get('/', [CustomOrderController::class, 'index'])->name('index');
    Route::post('/', [CustomOrderController::class, 'store'])->name('store');
    Route::get('/success', [CustomOrderController::class, 'success'])->name('success');
});

// Contact & Static Pages
Route::get('/about', [PageController::class, 'about'])->name('about');
Route::get('/contact', [ContactController::class, 'index'])->name('contact');
Route::post('/contact', [ContactController::class, 'store'])->name('contact.store');
Route::get('/privacy-policy', [PageController::class, 'privacy'])->name('legal.privacy');
Route::get('/refund-policy', [PageController::class, 'refunds'])->name('legal.refunds');
Route::get('/shipping-policy', [PageController::class, 'shipping'])->name('legal.shipping');
Route::get('/terms', [PageController::class, 'terms'])->name('legal.terms');

// Guest Authentication Routes
Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login']);
    Route::get('/register', [AuthController::class, 'showRegister'])->name('register');
    Route::post('/register', [AuthController::class, 'register']);

    Route::get('/forgot-password', [PasswordResetController::class, 'showLinkRequestForm'])->name('password.request');
    Route::post('/forgot-password', [PasswordResetController::class, 'sendResetLinkEmail'])->name('password.email');
    Route::get('/reset-password/{token}', [PasswordResetController::class, 'showResetForm'])->name('password.reset');
    Route::post('/reset-password', [PasswordResetController::class, 'reset'])->name('password.update');

    // Google OAuth Routes
    Route::get('/login/google', [CustomerApiController::class, 'googleRedirect'])->name('login.google');
    Route::get('/auth/google', [CustomerApiController::class, 'googleRedirect'])->name('auth.google');
    Route::get('/auth/google/callback', [CustomerApiController::class, 'googleCallback'])->name('auth.google.callback');
});

// Authenticated Customer Dashboard
Route::middleware('auth')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

    // Email Verification
    Route::get('/email/verify', [EmailVerificationController::class, 'notice'])->name('verification.notice');
    Route::get('/email/verify/{id}/{hash}', [EmailVerificationController::class, 'verify'])->middleware(['signed'])->name('verification.verify');
    Route::post('/email/verification-notification', [EmailVerificationController::class, 'send'])->middleware(['throttle:6,1'])->name('verification.send');

    // Wishlist
    Route::get('/account/wishlist', [WishlistController::class, 'index'])->name('account.wishlist');
    Route::post('/wishlist/toggle', [WishlistController::class, 'toggle'])->name('wishlist.toggle');

    // Product Review Submission
    Route::post('/products/{productId}/reviews', [ReviewController::class, 'store'])->name('reviews.store');

    // Account Area
    Route::prefix('account')->name('account.')->group(function () {
        Route::get('/orders', [OrderController::class, 'index'])->name('orders');
        Route::get('/orders/{orderNumber}', [OrderController::class, 'show'])->name('orders.show');
        Route::post('/orders/{orderNumber}/cancel', [OrderController::class, 'cancel'])->name('orders.cancel');
        Route::get('/orders/{orderNumber}/invoice', [OrderController::class, 'invoice'])->name('orders.invoice');

        Route::get('/profile', [AccountController::class, 'profile'])->name('profile');
        Route::patch('/profile', [AccountController::class, 'updateProfile'])->name('profile.update');

        Route::get('/change-password', [AccountController::class, 'changePassword'])->name('password');
        Route::patch('/change-password', [AccountController::class, 'updatePassword'])->name('password.update');

        Route::get('/addresses', [AddressController::class, 'index'])->name('addresses');
        Route::post('/addresses', [AddressController::class, 'store'])->name('addresses.store');
        Route::patch('/addresses/{address}/default', [AddressController::class, 'setDefault'])->name('addresses.default');
        Route::delete('/addresses/{address}', [AddressController::class, 'destroy'])->name('addresses.destroy');
    });
});
