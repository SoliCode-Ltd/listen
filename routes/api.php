<?php

use App\Http\Controllers\AdSpendController;
use App\Http\Controllers\Api\ExtensionConfigController;
use App\Http\Controllers\Api\MessageReaderController;
use App\Http\Controllers\StripeWebhookController;
use App\Http\Controllers\WhatsAppWebhookController;
use Illuminate\Support\Facades\Route;

Route::post('/stripe/webhook', StripeWebhookController::class);

// Agents on WhatsApp: Meta checks the address once (GET), then sends every message there (POST).
Route::get('/whatsapp/webhook', [WhatsAppWebhookController::class, 'verify'])->middleware('throttle:30,1');
Route::post('/whatsapp/webhook', [WhatsAppWebhookController::class, 'receive'])->middleware('throttle:1200,1');

// The day's advertising cost, sent by the script inside the Google Ads account (Billing → Spending).
Route::post('/ad-spend', AdSpendController::class)->middleware('throttle:30,1')->name('api.ad-spend');

Route::middleware('throttle:extension-api')->group(function (): void {
    Route::post('/reader/queue', [MessageReaderController::class, 'queue'])->name('api.reader.queue');
    Route::get('/reader/jobs', [MessageReaderController::class, 'list'])->name('api.reader.jobs');
    Route::get('/reader/profile', [MessageReaderController::class, 'profile'])->name('api.reader.profile');
});

// Public endpoint for extension remote config (no auth required).
Route::get('/extension/config', [ExtensionConfigController::class, 'config']);
