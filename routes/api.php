<?php

use ElgiborSolution\Support\Http\PackageRoutes;
use Illuminate\Support\Facades\Route;
use ESolution\LaravelEmail\Http\Controllers\{TemplateController,BroadcastController,WebhookController,TrackingController,SuppressionController};

// config('esolution_email.routes'): enabled, prefix, middleware (admin API), webhook_middleware (SendGrid),
// public_middleware (open pixel + unsubscribe links), send_throttle.
$can = fn (string $key) => 'can:'.config("esolution_email.permissions.$key");
$throttle = 'throttle:'.config('esolution_email.routes.send_throttle', '10,1');

PackageRoutes::api('esolution_email', function () use ($can, $throttle) {
    // templates
    Route::post('/templates', [TemplateController::class, 'store'])->middleware($can('templates_create'));
    Route::get('/templates', [TemplateController::class, 'index'])->middleware($can('templates_view'));

    // broadcasts
    Route::post('/broadcasts', [BroadcastController::class, 'create'])->middleware($can('broadcasts_create'));
    Route::post('/broadcasts/{broadcast}/recipients', [BroadcastController::class, 'addRecipients'])
        ->whereNumber('broadcast')->middleware([$can('broadcasts_edit'), $throttle]);
    Route::post('/broadcasts/{broadcast}/start', [BroadcastController::class, 'start'])
        ->whereNumber('broadcast')->middleware([$can('broadcasts_send'), $throttle]);

    // suppression list
    Route::get('/suppressions', [SuppressionController::class, 'index'])->middleware($can('suppressions_view'));
    Route::post('/suppressions', [SuppressionController::class, 'store'])->middleware($can('suppressions_create'));
    Route::delete('/suppressions/{suppression}', [SuppressionController::class, 'destroy'])
        ->whereNumber('suppression')->middleware($can('suppressions_delete'));
});

// SendGrid event webhook: provider format, signature verified in the controller.
PackageRoutes::webhooks('esolution_email', function () {
    Route::post('/webhook/sendgrid', [WebhookController::class, 'sendgrid'])->name('laravel_email.webhook.sendgrid');
});

// Open pixel (GIF) and unsubscribe pages (HTML/text): reached from email clients, never enveloped.
PackageRoutes::webhooks('esolution_email', function () {
    Route::get('/t/{token}', [TrackingController::class, 'pixel'])->name('laravel_email.track');
    // GET shows a confirm page; POST unsubscribes (confirm form and RFC 8058 one-click List-Unsubscribe-Post).
    Route::get('/u/{token}', [TrackingController::class, 'confirmUnsubscribe'])->name('laravel_email.unsubscribe.confirm');
    Route::post('/u/{token}', [TrackingController::class, 'unsubscribe'])->name('laravel_email.unsubscribe');
}, ['middleware' => config('esolution_email.routes.public_middleware', ['api', 'throttle:120,1'])]);
