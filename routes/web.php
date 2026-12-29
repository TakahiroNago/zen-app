
<?php

use App\Http\Controllers\AccountSettingsController;
use App\Http\Controllers\Admin\DashboardController as AdminDashboardController;
use App\Http\Controllers\Admin\UserController as AdminUserController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\GoogleAuthController;
use App\Http\Controllers\Auth\NewPasswordController;
use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Http\Controllers\Auth\RegisteredUserController;
use App\Http\Controllers\BillingController;
use App\Http\Controllers\ConsultationHistoryController;
use App\Http\Controllers\ConsultationReviewController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\DailyZengoController;
use App\Http\Controllers\SharedConsultationController;
use App\Http\Controllers\ZenController;
use Illuminate\Foundation\Auth\EmailVerificationRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use TakahiroNago\AppFoundation\Http\Controllers\StripeWebhookController;

Route::get('/', function (Request $request) {
    $locale = $request->user()?->preferredLocale()
        ?? $request->session()->get('locale')
        ?? $request->getPreferredLanguage(['en', 'ja']);

    if (! in_array($locale, ['en', 'ja'], true)) {
        $locale = 'en';
    }

    return redirect()->route('home', ['locale' => $locale]);
});

Route::post('/stripe/webhook', StripeWebhookController::class)->name('stripe.webhook');

Route::middleware('guest')->group(function () {
    Route::get('/auth/google', [GoogleAuthController::class, 'redirect'])->name('login.google');
    Route::get('/auth/google/callback', [GoogleAuthController::class, 'callback'])->name('login.google.callback');
});

Route::prefix('{locale}')
    ->where(['locale' => 'en|ja'])
    ->middleware('locale')
    ->group(function () {
        Route::get('/', [ZenController::class, 'index'])->name('home');

        // The consultation form now lives on the home page; keep old links working.
        Route::get('/zen', function (Request $request) {
            $request->session()->reflash();

            return redirect()->route('home');
        })->name('zen');

        Route::post('/zen/respond', [ZenController::class, 'respond'])->middleware(['active', 'throttle:consultations'])->name('zen.respond');

        Route::get('/shared-consultations/{token}', SharedConsultationController::class)
            ->where('token', '[a-f0-9]{64}')
            ->name('consultations.share');

        Route::get('/daily-zengo', DailyZengoController::class)->name('daily-zengo');
        Route::view('/plans', 'plans')->name('plans');
        Route::view('/about', 'about')->name('about');

        Route::view('/terms', 'legal.terms')->name('legal.terms');
        Route::view('/privacy', 'legal.privacy')->name('legal.privacy');
        Route::view('/specified-commercial-transactions', 'legal.commercial-transactions')
            ->name('legal.commercial-transactions');
        Route::view('/refund-credit-policy', 'legal.refund-credit-policy')
            ->name('legal.refund-credit-policy');
        Route::get('/contact', [ContactController::class, 'create'])->name('contact.create');
        Route::post('/contact', [ContactController::class, 'store'])->middleware('throttle:5,1')->name('contact.store');

        Route::middleware('active')->group(function () {
            Route::post('/billing/checkout', [BillingController::class, 'checkout'])->middleware(['auth', 'verified'])->name('billing.checkout');
            Route::post('/billing/portal', [BillingController::class, 'portal'])->middleware(['auth', 'verified'])->name('billing.portal');
            Route::post('/billing/plan', [BillingController::class, 'changePlan'])->middleware(['auth', 'verified'])->name('billing.plan.change');
            Route::post('/billing/subscription/cancel', [BillingController::class, 'cancelSubscription'])->middleware(['auth', 'verified'])->name('billing.subscription.cancel');
            Route::delete('/billing/plan', [BillingController::class, 'cancelPlanChange'])->middleware(['auth', 'verified'])->name('billing.plan.cancel');
            Route::get('/consultations/sidebar', [ConsultationHistoryController::class, 'sidebar'])->middleware(['auth', 'verified'])->name('consultations.sidebar');
            Route::post('/consultations/search', [ConsultationHistoryController::class, 'search'])->middleware(['auth', 'verified', 'throttle:consultation-search'])->name('consultations.search');
            Route::get('/review', ConsultationReviewController::class)->middleware(['auth', 'verified'])->name('review');
            Route::get('/consultations/{consultation}', [ConsultationHistoryController::class, 'show'])->name('consultations.show');
            Route::put('/consultations/{consultation}/daily-action', [ConsultationHistoryController::class, 'recordDailyAction'])->middleware(['auth', 'verified'])->name('consultations.daily-action');
            Route::post('/consultations/{consultation}/share', [ConsultationHistoryController::class, 'share'])->middleware('throttle:30,1')->block(lockSeconds: 10, waitSeconds: 5)->name('consultations.share-link');
            Route::delete('/consultations/{consultation}', [ConsultationHistoryController::class, 'destroy'])->name('consultations.destroy');
        });

        Route::middleware(['auth', 'active'])->group(function () {
            Route::get('/email/verify', function (Request $request) {
                if ($request->user()->hasVerifiedEmail()) {
                    return redirect()->intended(route('home'));
                }

                return view('auth.verify-email');
            })->name('verification.notice');

            Route::get('/email/verify/{id}/{hash}', function (EmailVerificationRequest $request) {
                $request->fulfill();

                if (! $request->user()->security_notifications_configured) {
                    return redirect()->route('account.security-notifications.setup');
                }

                return redirect()->route('home')->with('status', 'email-verified');
            })->middleware(['signed', 'throttle:6,1'])->name('verification.verify');

            Route::post('/email/verification-notification', function (Request $request) {
                if ($request->user()->hasVerifiedEmail()) {
                    return redirect()->route('home');
                }

                $request->user()->sendEmailVerificationNotification();

                return back()->with('status', 'verification-link-sent');
            })->middleware('throttle:6,1')->name('verification.send');
        });

        Route::middleware('guest')->group(function () {
            Route::get('/register', [RegisteredUserController::class, 'create'])->name('register');
            Route::post('/register', [RegisteredUserController::class, 'store'])->middleware('throttle:registrations')->name('register.store');
            Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login');
            Route::post('/login', [AuthenticatedSessionController::class, 'store'])->middleware('throttle:5,1')->name('login.store');
            Route::get('/forgot-password', [PasswordResetLinkController::class, 'create'])->name('password.request');
            Route::post('/forgot-password', [PasswordResetLinkController::class, 'store'])->middleware('throttle:password-resets')->name('password.email');
            Route::get('/reset-password/{token}', [NewPasswordController::class, 'create'])->name('password.reset');
            Route::post('/reset-password', [NewPasswordController::class, 'store'])->middleware('throttle:password-resets')->name('password.update');
        });

        Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])
            ->middleware(['auth', 'active'])
            ->name('logout');

        Route::middleware(['auth', 'active'])->prefix('account')->name('account.')->group(function () {
            Route::get('/email/verify/{user}', [AccountSettingsController::class, 'confirmEmailChange'])
                ->middleware(['signed', 'throttle:6,1'])
                ->name('email.verify');
        });

        Route::middleware(['auth', 'active', 'verified'])->prefix('account')->name('account.')->group(function () {
            Route::get('/security-notifications/setup', [AccountSettingsController::class, 'setupSecurityNotifications'])
                ->name('security-notifications.setup');
            Route::put('/security-notifications/setup', [AccountSettingsController::class, 'updateSecurityNotifications'])
                ->name('security-notifications.setup.update');
            Route::get('/settings', [AccountSettingsController::class, 'edit'])->name('settings.edit');
            Route::put('/settings', [AccountSettingsController::class, 'update'])->name('settings.update');
            Route::put('/settings/security-notifications', [AccountSettingsController::class, 'updateSecurityNotifications'])->name('settings.security-notifications.update');
            Route::put('/settings/email', [AccountSettingsController::class, 'requestEmailChange'])->name('settings.email.update');
            Route::delete('/settings', [AccountSettingsController::class, 'destroy'])->name('settings.destroy');
            Route::post('/settings/verify-password', [AccountSettingsController::class, 'verifyPassword'])
                ->middleware('throttle:6,1')
                ->name('settings.verify-password');
        });

        Route::prefix('admin')->name('admin.')->middleware(['auth', 'active', 'verified', 'admin'])->group(function () {
            Route::get('/', [AdminDashboardController::class, 'index'])->name('dashboard');
            Route::patch('/inquiries/{inquiry}/resolve', [AdminDashboardController::class, 'resolveInquiry'])->name('inquiries.resolve');
            Route::get('/users', [AdminUserController::class, 'index'])->name('users.index');
            Route::get('/users/{user}', [AdminUserController::class, 'show'])->name('users.show');
            Route::get('/users/{user}/edit', [AdminUserController::class, 'edit'])->name('users.edit');
            Route::put('/users/{user}', [AdminUserController::class, 'update'])->name('users.update');
            Route::patch('/users/{user}/suspend', [AdminUserController::class, 'suspend'])->name('users.suspend');
            Route::post('/users/{user}/password-reset', [AdminUserController::class, 'sendPasswordReset'])->name('users.password-reset');
        });
    });
