<?php

use App\Http\Controllers\Api\AdminApiController;
use App\Http\Controllers\Api\CustomerApiController;
use App\Http\Controllers\Api\StorefrontApiController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| REST API Routes — ProtoKeyLabs Full-Stack API
|--------------------------------------------------------------------------
*/

// Public Storefront Endpoints
Route::get('/home', [StorefrontApiController::class, 'home']);
Route::get('/products', [StorefrontApiController::class, 'products']);
Route::get('/products/{slug}', [StorefrontApiController::class, 'product']);
Route::get('/series', [StorefrontApiController::class, 'series']);
Route::get('/categories', [StorefrontApiController::class, 'categories']);
Route::post('/coupons/validate', [StorefrontApiController::class, 'validateCoupon']);
Route::post('/checkout', [StorefrontApiController::class, 'checkout']);
Route::post('/payment/verify', [StorefrontApiController::class, 'verifyPayment']);
Route::post('/custom-orders', [StorefrontApiController::class, 'customOrder']);
Route::post('/contact', [StorefrontApiController::class, 'contact']);

// Customer Auth & Account Endpoints
Route::prefix('auth')->group(function () {
    Route::post('/register', [CustomerApiController::class, 'register']);
    Route::post('/login', [CustomerApiController::class, 'login']);
    Route::post('/logout', [CustomerApiController::class, 'logout']);
    Route::get('/me', [CustomerApiController::class, 'me']);

    // Google OAuth Endpoints
    Route::get('/google/url', [CustomerApiController::class, 'getGoogleAuthUrl']);
    Route::get('/google/redirect', [CustomerApiController::class, 'googleRedirect']);
    Route::get('/google/callback', [CustomerApiController::class, 'googleCallback']);
    Route::post('/google', [CustomerApiController::class, 'googleVerify']);
    Route::get('/google', [CustomerApiController::class, 'googleRedirect']);

    // Password Reset Endpoints
    Route::post('/forgot-password', [CustomerApiController::class, 'forgotPassword']);
    Route::post('/reset-password', [CustomerApiController::class, 'resetPassword']);
});

Route::prefix('account')->group(function () {
    Route::get('/orders', [CustomerApiController::class, 'orders']);
    Route::get('/orders/{orderNumber}', [CustomerApiController::class, 'order']);
    Route::post('/orders/{orderNumber}/cancel', [CustomerApiController::class, 'cancelOrder']);

    // Cart Database Sync & Mutations
    Route::get('/cart', [CustomerApiController::class, 'getCart']);
    Route::post('/cart/sync', [CustomerApiController::class, 'syncCart']);
    Route::post('/cart/add', [CustomerApiController::class, 'addToCart']);
    Route::put('/cart/{id}', [CustomerApiController::class, 'updateCartQty']);
    Route::delete('/cart/{id}', [CustomerApiController::class, 'removeFromCart']);
    Route::delete('/cart', [CustomerApiController::class, 'clearCart']);

    // Wishlist
    Route::get('/wishlist', [CustomerApiController::class, 'wishlist']);
    Route::post('/wishlist/toggle', [CustomerApiController::class, 'toggleWishlist']);
    Route::post('/wishlist/sync', [CustomerApiController::class, 'syncWishlist']);

    Route::put('/profile', [CustomerApiController::class, 'updateProfile']);
    Route::put('/password', [CustomerApiController::class, 'changePassword']);

    Route::get('/addresses', [CustomerApiController::class, 'addresses']);
    Route::post('/addresses', [CustomerApiController::class, 'storeAddress']);
    Route::delete('/addresses/{id}', [CustomerApiController::class, 'deleteAddress']);
    Route::patch('/addresses/{id}/default', [CustomerApiController::class, 'setDefaultAddress']);
});

Route::post('/products/{productId}/reviews', [CustomerApiController::class, 'submitReview']);

// React Admin Panel Endpoints
Route::prefix('admin')->group(function () {
    Route::post('/auth/login', [AdminApiController::class, 'login']);
    Route::get('/auth/me', [AdminApiController::class, 'me']);
    Route::post('/auth/logout', [AdminApiController::class, 'logout']);

    Route::get('/stats', [AdminApiController::class, 'stats']);
    Route::post('/media/upload', [AdminApiController::class, 'uploadMedia']);
    Route::post('/media/cloudinary-signature', [AdminApiController::class, 'cloudinarySignature']);

    // Products CRUD
    Route::get('/products', [AdminApiController::class, 'getProducts']);
    Route::post('/products', [AdminApiController::class, 'storeProduct']);
    Route::put('/products/{id}', [AdminApiController::class, 'updateProduct']);
    Route::delete('/products/{id}', [AdminApiController::class, 'deleteProduct']);

    // Orders Management
    Route::get('/orders', [AdminApiController::class, 'getOrders']);
    Route::put('/orders/{id}/status', [AdminApiController::class, 'updateOrderStatus']);
    Route::put('/orders/{id}/tracking', [AdminApiController::class, 'updateOrderTracking']);

    // Customers
    Route::get('/customers', [AdminApiController::class, 'getCustomers']);
    Route::patch('/customers/{id}/toggle-active', [AdminApiController::class, 'toggleCustomerActive']);

    // Coupons
    Route::get('/coupons', [AdminApiController::class, 'getCoupons']);
    Route::post('/coupons', [AdminApiController::class, 'storeCoupon']);
    Route::delete('/coupons/{id}', [AdminApiController::class, 'deleteCoupon']);

    // Reviews Moderation
    Route::get('/reviews', [AdminApiController::class, 'getReviews']);
    Route::patch('/reviews/{id}/toggle-approved', [AdminApiController::class, 'toggleReviewApproved']);
    Route::post('/reviews/{id}/reply', [AdminApiController::class, 'replyReview']);
    Route::delete('/reviews/{id}', [AdminApiController::class, 'deleteReview']);

    // Custom Commissions
    Route::get('/custom-orders', [AdminApiController::class, 'getCustomOrders']);
    Route::put('/custom-orders/{id}', [AdminApiController::class, 'updateCustomOrder']);

    // Series & Categories
    Route::get('/series', [AdminApiController::class, 'getSeries']);
    Route::post('/series', [AdminApiController::class, 'storeSeries']);
    Route::delete('/series/{id}', [AdminApiController::class, 'deleteSeries']);

    Route::get('/categories', [AdminApiController::class, 'getCategories']);
    Route::post('/categories', [AdminApiController::class, 'storeCategory']);
    Route::delete('/categories/{id}', [AdminApiController::class, 'deleteCategory']);

    // Settings
    Route::get('/settings', [AdminApiController::class, 'getSettings']);
    Route::post('/settings', [AdminApiController::class, 'updateSettings']);
});
