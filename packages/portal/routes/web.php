<?php

declare(strict_types=1);

use Core\Portal\Presentation\Http\Controllers\DirectLoginController;
use Core\Portal\Presentation\Http\Controllers\PortalInvoiceDocumentController;
use Core\Portal\Presentation\Http\Controllers\PortalPagesController;
use Core\Portal\Presentation\Http\Middleware\AuthenticatePortal;
use Core\Portal\Presentation\Http\Middleware\PortalSecurityHeaders;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Portal pages — registered by PortalServiceProvider (ADR-0075)
|--------------------------------------------------------------------------
|
| No `web` group on purpose: the portal has its own cookie, its own CSRF
| token and its own headers; the console's session stack must not touch it.
| A route that is not listed here does not exist.
*/

Route::middleware([PortalSecurityHeaders::class])
    ->prefix('portal')
    ->group(function (): void {
        // The one-time link: exchanged for the cookie, then gone.
        Route::get('/enter/{token}', [PortalPagesController::class, 'enter'])
            ->where('token', '[A-Za-z0-9_-]{20,128}')
            ->middleware('throttle:portal-enter')
            ->name('portal.enter');

        // ADR-0075 §2 — the login by code, off unless the project turned it on.
        Route::middleware('throttle:portal-login')->group(function (): void {
            Route::get('/{projectId}/login', [DirectLoginController::class, 'form'])->whereUuid('projectId')->name('portal.login');
            Route::post('/{projectId}/login', [DirectLoginController::class, 'send'])->whereUuid('projectId')->name('portal.login.send');
            Route::post('/{projectId}/login/verify', [DirectLoginController::class, 'verify'])->whereUuid('projectId')->name('portal.login.verify');
        });

        Route::get('/theme.css', [PortalPagesController::class, 'theme'])->middleware('throttle:portal-theme')->name('portal.theme');

        // ADR-0134 §3 — the theme the customer chose. Outside the
        // authenticated group: the choice is a preference, not a secret,
        // and the login page offers it too. The CSP (`form-action
        // 'self'`) already forbids a foreign site from posting here.
        Route::post('/theme', [PortalPagesController::class, 'setTheme'])->middleware('throttle:portal-theme')->name('portal.theme.set');

        Route::middleware(['throttle:portal', AuthenticatePortal::class])->group(function (): void {
            Route::get('/', [PortalPagesController::class, 'home'])->name('portal.home');
            Route::get('/subscriptions', [PortalPagesController::class, 'subscriptions'])->name('portal.subscriptions');
            Route::post('/subscriptions/{subscriptionId}/cancel', [PortalPagesController::class, 'cancel'])
                ->whereUuid('subscriptionId')
                ->name('portal.subscriptions.cancel');
            Route::post('/subscriptions/{subscriptionId}/change-plan', [PortalPagesController::class, 'changePlan'])
                ->whereUuid('subscriptionId')
                ->name('portal.subscriptions.change-plan');
            Route::post('/plans/{planCode}/subscribe', [PortalPagesController::class, 'subscribe'])
                ->where('planCode', '[a-z0-9][a-z0-9_-]{0,63}')
                ->name('portal.plans.subscribe');
            // ADR-0136 §2 — the customer asks for his bill: the first
            // invoice of the contract is issued, and the period starts on
            // that day.
            Route::post('/subscriptions/{subscriptionId}/invoice', [PortalPagesController::class, 'issueInvoice'])
                ->whereUuid('subscriptionId')
                ->name('portal.subscriptions.invoice');
            // ADR-0136 §3 — the customer abandons an order that has no
            // invoice yet.
            Route::post('/subscriptions/{subscriptionId}/abandon', [PortalPagesController::class, 'abandonOrder'])
                ->whereUuid('subscriptionId')
                ->name('portal.subscriptions.abandon');
            Route::post('/subscriptions/{subscriptionId}/keep', [PortalPagesController::class, 'keepRenewing'])->whereUuid('subscriptionId')->name('portal.subscriptions.keep');
            Route::post('/subscriptions/{subscriptionId}/renew', [PortalPagesController::class, 'renew'])->whereUuid('subscriptionId')->name('portal.subscriptions.renew');
            Route::get('/plans', [PortalPagesController::class, 'plans'])->name('portal.plans');
            Route::get('/payments', [PortalPagesController::class, 'payments'])->name('portal.payments');
            Route::get('/profile', [PortalPagesController::class, 'profile'])->name('portal.profile');
            Route::get('/invoices', [PortalPagesController::class, 'invoices'])->name('portal.invoices');
            Route::get('/invoices/{invoiceId}', [PortalPagesController::class, 'invoice'])->whereUuid('invoiceId')->name('portal.invoice');
            // ADR-0125 §1 — the printable invoice of the customer, with the
            // header of the project: the very document the API and the
            // console show.
            Route::get('/invoices/{invoiceId}/document', [PortalInvoiceDocumentController::class, 'document'])->whereUuid('invoiceId')->name('portal.invoices.document');
            Route::post('/invoices/{invoiceId}/pay', [PortalPagesController::class, 'pay'])->whereUuid('invoiceId')->name('portal.invoice.pay');
            // ADR-0134 §4 — the customer abandons an order he does not
            // want to pay: the invoice is annulled, the pack grants
            // nothing.
            Route::post('/invoices/{invoiceId}/abandon', [PortalPagesController::class, 'abandon'])->whereUuid('invoiceId')->name('portal.invoice.abandon');
            Route::get('/usage', [PortalPagesController::class, 'usage'])->name('portal.usage');
            // ADR-0119 §3 — l'achat d'un pack. Le code du pack voyage
            // dans le corps : il ne désigne pas une ressource d'un autre
            // client, et le Core le résout dans le projet de la session.
            Route::post('/packs', [PortalPagesController::class, 'buyPack'])->name('portal.packs.purchase');
            Route::post('/logout', [PortalPagesController::class, 'logout'])->name('portal.logout');
        });
    });
