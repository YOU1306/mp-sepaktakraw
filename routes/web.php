<?php

use App\Http\Controllers\AadhaarVerificationController;
use App\Http\Controllers\AccountSecurityController;
use App\Http\Controllers\ContentController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\FederationRegistrationController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\IndividualRegistrationController;
use App\Http\Controllers\MembershipController;
use App\Http\Controllers\PasswordChangeController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\PaymentReceiptController;
use App\Http\Controllers\RegistrationController;
use App\Http\Controllers\RegulationController;
use App\Http\Controllers\VerificationController;
use App\Http\Controllers\WebhookController;
use App\Models\Content;
use Illuminate\Support\Facades\Route;

Route::get('/', HomeController::class)->name('home');

Route::get('/news', fn () => app(ContentController::class)->index('news'))->name('content.index.news');
Route::get('/notices', fn () => app(ContentController::class)->index('notices'))->name('content.index.notices');
Route::get('/results', fn () => app(ContentController::class)->index('results'))->name('content.index.results');
Route::get('/events', fn () => app(ContentController::class)->index('events'))->name('content.index.events');

Route::get('/rules-regulations', [RegulationController::class, 'index'])->name('regulations.index');
Route::get('/rules-regulations/{regulation}/view', [RegulationController::class, 'show'])->name('regulations.show');

// Registration landing (individual / federation flows)
Route::get('/register', [RegistrationController::class, 'index'])->name('register');

Route::prefix('register')->name('register.')->group(function () {
    Route::get('/individual', [IndividualRegistrationController::class, 'create'])->name('individual');
    Route::post('/individual', [IndividualRegistrationController::class, 'store'])->name('individual.store');
    Route::get('/individual/success', [IndividualRegistrationController::class, 'success'])->name('individual.success');

    Route::get('/federation', [FederationRegistrationController::class, 'create'])->name('federation');
    Route::post('/federation', [FederationRegistrationController::class, 'store'])->name('federation.store');
    Route::get('/federation/success', [FederationRegistrationController::class, 'success'])->name('federation.success');

    Route::post('/otp/send', [VerificationController::class, 'send'])->name('otp.send');
    Route::post('/otp/verify', [VerificationController::class, 'verify'])->name('otp.verify');
    Route::post('/aadhaar/secure-qr/verify', [AadhaarVerificationController::class, 'verifySecureQr'])
        ->name('aadhaar.secure-qr.verify');

    Route::get('/payment/{reference}', [PaymentController::class, 'show'])->name('payment');
    Route::post('/payment/{reference}', [PaymentController::class, 'process'])->name('payment.process');
});

Route::middleware('auth')->group(function () {
    Route::get('/dashboard', DashboardController::class)->name('dashboard');

    Route::get('/password/change', [PasswordChangeController::class, 'edit'])->name('password.change');
    Route::post('/password/change', [PasswordChangeController::class, 'update'])->name('password.change.update');
    Route::get('/account/security', AccountSecurityController::class)
        ->middleware('password.confirm')
        ->name('account.security');

    Route::get('/membership/renew', [MembershipController::class, 'show'])->name('membership.renew');
    Route::post('/membership/renew', [MembershipController::class, 'process'])->name('membership.renew.process');
    Route::get('/membership/renew/{payment}/checkout', [MembershipController::class, 'checkout'])->name('membership.checkout');
    Route::post('/membership/renew/{payment}/confirm', [MembershipController::class, 'confirm'])->name('membership.renew.confirm');

    Route::post('/notifications/{notification}/read', [DashboardController::class, 'markNotificationRead'])->name('notifications.read');

    Route::get('/documents/{document}', [DocumentController::class, 'show'])->name('documents.show');
});

Route::get('/{type}/{content:slug}', [ContentController::class, 'show'])
    ->whereIn('type', ['news', 'notices', 'results', 'events'])
    ->name('content.show');

Route::get('/page/{slug}', [ContentController::class, 'page'])->name('page.show');

Route::get('/payments/{payment}/receipt', PaymentReceiptController::class)->name('payments.receipt');

// Razorpay webhook — authoritative confirmation of a captured payment.
// CSRF is exempted (see bootstrap/app.php) because Razorpay signs the raw body.
Route::post('/webhooks/payment', [WebhookController::class, 'handle'])->name('webhooks.payment');

Route::bind('content', fn (string $value) => Content::query()->where('slug', $value)->firstOrFail());
