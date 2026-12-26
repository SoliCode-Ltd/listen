<?php

use App\Http\Controllers\AdsConversionsController;
use App\Http\Controllers\AdSpendController;
use App\Http\Controllers\Api\ExtensionConfigController;
use App\Http\Controllers\Api\MessageReaderController;
use App\Http\Controllers\EmailNoticesController;
use App\Http\Controllers\StripeWebhookController;
use App\Http\Controllers\WhatsAppWebhookController;
use Illuminate\Support\Facades\Route;

Route::post('/stripe/webhook', StripeWebhookController::class);

// Agents on WhatsApp: Meta checks the address once (GET), then sends every message there (POST).
Route::get('/whatsapp/webhook', [WhatsAppWebhookController::class, 'verify'])->middleware('throttle:30,1');
Route::post('/whatsapp/webhook', [WhatsAppWebhookController::class, 'receive'])->middleware('throttle:1200,1');

// Amazon's notices about email sent through it: an email came back, or its reader reported it as
// spam (Emails → Mailbox shows this address). Amazon signs each one, and one that is unsigned,
// wrongly signed or from another topic is refused before it is read (App\Support\Mail\AmazonNotices).
Route::post('/email/notices', EmailNoticesController::class)->middleware('throttle:1200,1')->name('api.email-notices');

// The day's advertising cost, sent by the script inside the Google Ads account (Billing → Spending).
Route::post('/ad-spend', AdSpendController::class)->middleware('throttle:30,1')->name('api.ad-spend');

// The paid sales that came from an ad click, fetched every day by a schedule inside the Google Ads
// account (Billing → Spending → "Google Ads sales links"). The secret is in the address, as Google
// only asks for an address; a wrong one is "not found". Counted by itself (the last word), so
// nothing else asked from the same address uses up Google's turn.
Route::middleware('throttle:30,1,ads-conversions')->group(function (): void {
    Route::get('/ads-conversions/{token}/purchases.csv', [AdsConversionsController::class, 'purchases'])->name('api.ads-conversions.purchases');
    Route::get('/ads-conversions/{token}/trials.csv', [AdsConversionsController::class, 'trials'])->name('api.ads-conversions.trials');
});

Route::middleware('throttle:extension-api')->group(function (): void {
    Route::post('/reader/queue', [MessageReaderController::class, 'queue'])->name('api.reader.queue');
    Route::get('/reader/jobs', [MessageReaderController::class, 'list'])->name('api.reader.jobs');
    Route::get('/reader/profile', [MessageReaderController::class, 'profile'])->name('api.reader.profile');
});

// Public endpoint for extension remote config (no auth required).
Route::get('/extension/config', [ExtensionConfigController::class, 'config']);
