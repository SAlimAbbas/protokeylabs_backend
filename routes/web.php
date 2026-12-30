<?php

use App\Http\Controllers\RazorpayWebhookController;
use App\Http\Controllers\SitemapController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes — ProtoKeyLabs
|--------------------------------------------------------------------------
*/

Route::get('/', function () {
    return response()->json(['status' => 'ok']);
})->name('api.status');

Route::get('/sitemap.xml', [SitemapController::class, 'index'])
    ->name('sitemap');

// Razorpay Webhook (CSRF exempt)
Route::post('/webhooks/razorpay', [RazorpayWebhookController::class, 'handle'])
    ->middleware('throttle:webhook')
    ->name('webhook.razorpay');
