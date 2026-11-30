<?php

use App\Http\Controllers\RazorpayWebhookController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes — ProtoKeyLabs
|--------------------------------------------------------------------------
*/

Route::get('/', function () {
    return response()->json(['status' => 'ok']);
})->name('api.status');

// Razorpay Webhook (CSRF exempt)
Route::post('/webhooks/razorpay', [RazorpayWebhookController::class, 'handle'])
    ->middleware('throttle:webhook')
    ->name('webhook.razorpay');
