<?php

declare(strict_types=1);

/**
 * A static preview of the real portal pages — the real Blade views, the
 * real stylesheet, fake data. It writes one HTML file the customer can open
 * in a browser to judge the design before the deployment.
 *
 * Usage (inside the app container):
 *     php tools/preview/portal_preview.php [target.html]
 */

use Core\Portal\Application\Support\PortalPalette;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;

require __DIR__.'/../../vendor/autoload.php';

/** @var Application $app */
$app = require_once __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

/**
 * @param array<string, mixed> $props
 */
$obj = static fn (array $props): object => (object) $props;

$branding = $obj([
    'displayName' => 'Auto-école du Centre',
    'logoUrl' => null,
    'supportUrl' => 'https://exemple.cm/aide',
    'allowSelfCancel' => true,
    'allowPlanChange' => true,
]);

$principal = $obj([
    'branding' => $branding,
    'returnUrl' => 'https://exemple.cm',
    'customerRef' => 'AE0031',
    'readOnly' => false,
]);

$invoice = static fn (string $id, string $number, string $status, string $issued, ?string $due, int $total): object => $obj([
    'id' => $id,
    'number' => $number,
    'status' => $status,
    'issuedAt' => $issued,
    'dueAt' => $due,
    'totalMinor' => $total,
    'amountPaidMinor' => $status === 'paid' ? $total : 0,
    'currency' => 'XAF',
]);

$subscription = $obj([
    'id' => 'sub-1',
    'planCode' => 'pro',
    'status' => 'active',
    'priceMinor' => 60_000,
    'currency' => 'XAF',
    'intervalUnit' => 'month',
    'intervalCount' => 1,
    'currentPeriodStart' => '2026-11-12',
    'currentPeriodEnd' => '2026-12-12',
    'trialEndsAt' => null,
    'createdAt' => '2025-03-04',
    'pendingPlanVersionId' => null,
    'cancelAtPeriodEnd' => false,
]);

$entitlement = $obj([
    'type' => 'limit',
    'key' => 'whatsapp_messages',
    'enabled' => true,
    'used' => 320,
    'limit' => 500,
    'windowEnd' => '2026-12-12',
]);

$home = $obj([
    'customerName' => 'Auto École du Centre',
    'dueByCurrency' => ['XAF' => 60_000],
    'nextDueAt' => '2026-12-12',
    'nextRenewalAt' => '2026-12-12',
    'paidLast12Months' => ['XAF' => 720_000],
    'openInvoices' => [$invoice('i-1', 'FACT-2026-000042', 'open', '2026-11-12', '2026-12-12', 60_000)],
    'recentInvoices' => [
        $invoice('i-1', 'FACT-2026-000042', 'open', '2026-11-12', '2026-12-12', 60_000),
        $invoice('i-2', 'FACT-2026-000031', 'paid', '2026-10-12', '2026-11-12', 60_000),
        $invoice('i-3', 'FACT-2026-000019', 'paid', '2026-09-12', '2026-10-12', 60_000),
    ],
    'subscriptions' => [$subscription],
    'entitlements' => $obj(['active' => true, 'entitlements' => [$entitlement]]),
]);

$invoices = [
    $invoice('i-1', 'FACT-2026-000042', 'open', '2026-11-12', '2026-12-12', 60_000),
    $invoice('i-2', 'FACT-2026-000031', 'paid', '2026-10-12', '2026-11-12', 60_000),
    $invoice('i-3', 'FACT-2026-000019', 'paid', '2026-09-12', '2026-10-12', 60_000),
    $invoice('i-4', 'FACT-2026-000008', 'void', '2026-08-12', '2026-09-12', 60_000),
];

$plans = new class
{
    public bool $canSubscribe = false;

    public string $formNonce = 'preview-nonce';

    public ?string $changeableSubscriptionId = 'sub-1';

    /** ADR-0137 §5 — the change **now** is not offered here. */
    public ?string $immediateSubscriptionId = null;

    /** @var list<object> */
    public array $options;

    public function __construct()
    {
        $plan = static fn (string $code, string $name, ?string $description, int $price, array $highlights, bool $current): object => (object) [
            'code' => $code,
            'name' => $name,
            'description' => $description,
            'priceMinor' => $price,
            'currency' => 'XAF',
            'intervalUnit' => 'month',
            'intervalCount' => 1,
            'highlights' => $highlights,
            'isCurrent' => $current,
        ];

        $this->options = [
            $plan('decouverte', 'Découverte', 'Pour démarrer', 25_000, ['50 élèves', '1 véhicule'], false),
            $plan('pro', 'Pro', null, 60_000, ['200 élèves', '5 véhicules', 'Support prioritaire'], true),
            $plan('fleet', 'Fleet', null, 140_000, ['Élèves illimités', 'Support prioritaire'], false),
        ];
    }

    public function canChange(): bool
    {
        return true;
    }

    public function canChangeNow(): bool
    {
        return false;
    }
};

$pages = [
    '1 — Accueil' => ['home', ['home' => $home]],
    '2 — Mon abonnement' => ['subscriptions', ['subscriptions' => [$subscription], 'nonce' => 'preview-nonce']],
    '3 — Factures' => ['invoices', ['invoices' => $invoices]],
    '4 — Offres et tarifs' => ['plans', ['plans' => $plans]],
];

$css = (string) file_get_contents(__DIR__.'/../../public/assets/portal/portal.css');
$palette = PortalPalette::css('#1d4ed8');

/**
 * @param array<string, mixed> $data
 */
$render = static function (string $view, array $data) use ($principal, $css, $palette): string {
    /** @var array<string, mixed> $payload */
    $payload = $data + ['principal' => $principal, 'csrf' => 'preview-token'];

    // The view name is built at runtime: PHPStan cannot resolve it to a
    // `view-string` (the repo's own pattern — tests/Feature/Portal).
    $html = view('portal::'.$view, $payload)->render(); // @phpstan-ignore argument.type

    // The two stylesheets are inlined: the preview is one file, offline.
    $html = str_replace(
        '<link rel="stylesheet" href="/assets/portal/portal.css">',
        '<style>'.$css.'</style>',
        $html,
    );

    $html = (string) preg_replace('#<link rel="stylesheet" href="/portal/theme\.css[^"]*">#', '<style>'.$palette.'</style>', $html);

    return $html;
};

$frames = '';
foreach ($pages as $label => [$view, $data]) {
    $light = $render($view, $data);
    $dark = str_replace('data-theme="auto"', 'data-theme="dark"', $light);

    foreach (['clair' => $light, 'sombre' => $dark] as $tone => $html) {
        $frames .= '<figure><figcaption>'.htmlspecialchars($label).' — thème '.$tone.'</figcaption>'
            .'<iframe title="'.htmlspecialchars($label.' '.$tone).'" srcdoc="'.htmlspecialchars($html, ENT_QUOTES).'"></iframe></figure>';
    }
}

$page = <<<'HTML'
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Portail — rendu réel (v2)</title>
<style>
  body { margin: 0; padding: 24px; background: #eceff4; font: 14px/1.5 ui-sans-serif, system-ui, sans-serif; color: #0b1220; }
  h1 { font-size: 20px; margin: 0 0 4px; }
  p.lead { margin: 0 0 20px; color: #556074; }
  .grid { display: grid; gap: 20px; grid-template-columns: repeat(auto-fit, minmax(520px, 1fr)); }
  figure { margin: 0; background: #fff; border: 1px solid #d9dee7; border-radius: 12px; overflow: hidden; }
  figcaption { padding: 8px 12px; font-weight: 650; border-bottom: 1px solid #d9dee7; background: #fafbfc; }
  iframe { display: block; width: 100%; height: 640px; border: 0; }
</style>
</head>
<body>
<h1>Espace client — rendu réel</h1>
<p class="lead">Les vues et la feuille de style livrées, avec des données fictives. Chaque écran est rendu deux fois : thème clair et thème sombre.</p>
<div class="grid">
HTML;

$page .= $frames.'</div></body></html>';

$target = $argv[1] ?? __DIR__.'/../../build/portal-preview.html';

if (! is_dir(dirname($target))) {
    mkdir(dirname($target), 0755, true);
}

file_put_contents($target, $page);

echo 'written: '.$target.' ('.strlen($page).' bytes)'.PHP_EOL;
