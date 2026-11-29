<?php

declare(strict_types=1);

namespace Core\Portal\Tests\Integration;

use Core\Billing\Contracts\ApproveManualReceipt;
use Core\Billing\Contracts\ApproveManualReceiptCommand;
use Core\Billing\Contracts\ConsumeUsage;
use Core\Billing\Contracts\ConsumeUsageCommand;
use Core\Billing\Contracts\CreatePlan;
use Core\Billing\Contracts\CreatePlanCommand;
use Core\Billing\Contracts\CreatePlanVersion;
use Core\Billing\Contracts\CreatePlanVersionCommand;
use Core\Billing\Contracts\CreateSubscription;
use Core\Billing\Contracts\CreateSubscriptionCommand;
use Core\Billing\Contracts\GetEntitlements;
use Core\Billing\Contracts\GetEntitlementsCommand;
use Core\Billing\Contracts\ManageBillingSettings;
use Core\Billing\Contracts\PublishPlanVersion;
use Core\Billing\Contracts\PublishPlanVersionCommand;
use Core\Billing\Contracts\RecordManualReceipt;
use Core\Billing\Contracts\RecordManualReceiptCommand;
use Core\Billing\Contracts\SaveBillingSettingsCommand;
use Core\Billing\Contracts\UpsertCustomer;
use Core\Billing\Contracts\UpsertCustomerCommand;
use Core\Identity\Contracts\CreateOrganization;
use Core\Identity\Contracts\CreateOrganizationCommand;
use Core\Identity\Contracts\CreateProject;
use Core\Identity\Contracts\CreateProjectCommand;
use Core\Identity\Contracts\IssueApiKey;
use Core\Identity\Contracts\IssueApiKeyCommand;
use Core\Portal\Contracts\ManagePortalSettings;
use Core\Portal\Contracts\SavePortalSettingsCommand;
use Core\Support\Access\AccessScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * ADR-0134 — the three gestures the customer could not find.
 *
 * 1. the customer changes his offer from the page where he asks for it ;
 * 2. the customer abandons an order he does not want to pay ;
 * 3. the customer chooses his theme — light, dark, or the system's.
 *
 * The portal ships no script: the theme travels in a cookie, written by a
 * form.
 */
final class PortalOrderAndThemeTest extends TestCase
{
    use RefreshDatabase;

    private const METER = 'whatsapp_messages';

    // ------------------------------------------------------------ changement d'offre

    #[Test]
    public function la_page_mon_abonnement_propose_de_changer_d_offre(): void
    {
        [$token, $projectId] = $this->project();
        $this->customer($projectId, 'AE0001');
        $this->plan($projectId);
        $this->subscription($projectId, 'AE0001');

        $cookie = $this->openSession($token, 'AE0001');

        // ADR-0134 §1 — le geste est là, sur la page où la question se pose.
        $this->withUnencryptedCookie('portal', $cookie)->get('/portal/subscriptions')
            ->assertOk()
            ->assertSee('Changer d\'offre', false)
            ->assertSee('Le tarif choisi s\'applique à la fin de la période en cours', false);
    }

    #[Test]
    public function le_projet_peut_refuser_le_changement_d_offre(): void
    {
        [$token, $projectId] = $this->project();
        $this->customer($projectId, 'AE0001');
        $this->plan($projectId);
        $this->subscription($projectId, 'AE0001');

        // ADR-0134 §2 — le geste reste fermable : le refus de l'opérateur
        // est respecté, et le portail ne promet pas ce qu'il refuse.
        $this->portalSettings($projectId, allowPlanChange: false);

        $cookie = $this->openSession($token, 'AE0001');

        $this->withUnencryptedCookie('portal', $cookie)->get('/portal/subscriptions')
            ->assertOk()
            ->assertDontSee('Changer d\'offre', false);
    }

    // ------------------------------------------------------------ commande abandonnée

    #[Test]
    public function le_client_annule_une_commande_non_reglee(): void
    {
        [$token, $projectId] = $this->project();
        $this->customer($projectId, 'AE0001');
        $this->plan($projectId);
        $this->subscription($projectId, 'AE0001');
        $this->catalogue($projectId);
        $this->consume($projectId, 'AE0001', 100);

        $cookie = $this->openSession($token, 'AE0001');
        $invoiceId = $this->buyPack($cookie);

        // La facture offre le geste : c'est elle que le client veut
        // abandonner.
        $this->withUnencryptedCookie('portal', $cookie)->get('/portal/invoices/'.$invoiceId)
            ->assertOk()
            ->assertSee('Annuler cette commande');

        $this->withUnencryptedCookie('portal', $cookie)
            ->post('/portal/invoices/'.$invoiceId.'/abandon', ['_csrf' => $this->csrfOf($cookie)])
            ->assertRedirect('/portal/invoices');

        // La facture est annulée, jamais supprimée (ADR-0094 §5).
        self::assertSame('void', DB::table('invoices')->where('id', $invoiceId)->value('status'));
        self::assertSame(1, DB::table('event_outbox')->where('type', 'invoice.voided')->count());

        // Le pack n'a rien donné (ADR-0117 §4) et le quota n'a pas bougé.
        self::assertSame('canceled', DB::table('subscription_supplements')->value('status'));
        self::assertSame(100, $this->limit($projectId));
    }

    #[Test]
    public function une_facture_annulee_ne_propose_plus_de_paiement(): void
    {
        [$token, $projectId] = $this->project();
        $this->customer($projectId, 'AE0001');
        $this->plan($projectId);
        $this->subscription($projectId, 'AE0001');
        $this->catalogue($projectId);
        $this->consume($projectId, 'AE0001', 100);

        $cookie = $this->openSession($token, 'AE0001');
        $invoiceId = $this->buyPack($cookie);

        $this->withUnencryptedCookie('portal', $cookie)
            ->post('/portal/invoices/'.$invoiceId.'/abandon', ['_csrf' => $this->csrfOf($cookie)])
            ->assertRedirect('/portal/invoices');

        // L'historique reste vrai : la facture est là, marquée « Annulée »,
        // et elle n'a plus rien à régler.
        $this->withUnencryptedCookie('portal', $cookie)->get('/portal/invoices/'.$invoiceId)
            ->assertOk()
            ->assertSee('Annulée')
            ->assertDontSee('Payer cette facture')
            ->assertDontSee('Annuler cette commande');
    }

    #[Test]
    public function la_commande_abandonnee_ne_bloque_pas_une_nouvelle_souscription(): void
    {
        [$token, $projectId] = $this->project();
        $this->customer($projectId, 'AE0001');
        $this->plan($projectId);
        $this->catalogue($projectId);
        $this->consume($projectId, 'AE0001', 100);

        // Un contrat payé : sa première facture est émise, et le contrat
        // attend son règlement (ADR-0072 §2).
        $this->subscription($projectId, 'AE0001', trialDays: 0);

        $cookie = $this->openSession($token, 'AE0001');

        $invoiceId = DB::table('invoices')->latest('created_at')->value('id');
        self::assertIsString($invoiceId);
        self::assertSame('incomplete', DB::table('subscriptions')->value('status'));

        $this->withUnencryptedCookie('portal', $cookie)
            ->post('/portal/invoices/'.$invoiceId.'/abandon', ['_csrf' => $this->csrfOf($cookie)])
            ->assertRedirect('/portal/invoices');

        // ADR-0134 §4 — le contrat incomplet part avec la commande : le
        // client n'est pas bloqué 72 h par un ordre qu'il a abandonné.
        self::assertSame('void', DB::table('invoices')->where('id', $invoiceId)->value('status'));
        self::assertSame('canceled', DB::table('subscriptions')->value('status'));
    }

    #[Test]
    public function la_facture_d_un_autre_client_est_introuvable(): void
    {
        [$token, $projectId] = $this->project();
        $this->customer($projectId, 'AE0001');
        $this->customer($projectId, 'AE0002');
        $this->plan($projectId);
        $this->subscription($projectId, 'AE0001');
        $this->catalogue($projectId);
        $this->consume($projectId, 'AE0001', 100);

        $cookie = $this->openSession($token, 'AE0001');
        $invoiceId = $this->buyPack($cookie);

        // Un autre client du même projet : la facture d'un autre n'existe
        // pas pour lui (G15 — jamais « interdit », toujours « introuvable »).
        $otherCookie = $this->openSession($token, 'AE0002');

        $this->withUnencryptedCookie('portal', $otherCookie)
            ->post('/portal/invoices/'.$invoiceId.'/abandon', ['_csrf' => $this->csrfOf($otherCookie)])
            ->assertStatus(404);

        // La facture est intacte.
        self::assertSame('open', DB::table('invoices')->where('id', $invoiceId)->value('status'));
    }

    #[Test]
    public function une_facture_deja_reglee_ne_se_annule_pas(): void
    {
        [$token, $projectId] = $this->project();
        $this->customer($projectId, 'AE0001');
        $this->plan($projectId);
        $this->subscription($projectId, 'AE0001');
        $this->catalogue($projectId);
        $this->consume($projectId, 'AE0001', 100);

        $cookie = $this->openSession($token, 'AE0001');
        $invoiceId = $this->buyPack($cookie);

        // L'argent est arrivé : annuler serait un remboursement, pas une
        // annulation (ADR-0073 §3).
        $this->settle($projectId, $invoiceId, 250_000);

        $this->withUnencryptedCookie('portal', $cookie)
            ->post('/portal/invoices/'.$invoiceId.'/abandon', ['_csrf' => $this->csrfOf($cookie)])
            ->assertStatus(422)
            ->assertSee('Un règlement a déjà été reçu');

        self::assertSame('paid', DB::table('invoices')->where('id', $invoiceId)->value('status'));
    }

    // ------------------------------------------------------------ thème

    #[Test]
    public function le_choix_de_theme_ecrit_le_cookie_et_l_attribut(): void
    {
        [$token, $projectId] = $this->project();
        $this->customer($projectId, 'AE0001');
        $this->plan($projectId);
        $this->subscription($projectId, 'AE0001');

        $cookie = $this->openSession($token, 'AE0001');

        $response = $this->withUnencryptedCookie('portal', $cookie)->post('/portal/theme', [
            '_csrf' => $this->csrfOf($cookie),
            'theme' => 'light',
            'return' => '/portal/subscriptions',
        ]);

        $response->assertRedirect('/portal/subscriptions');

        $theme = collect($response->headers->getCookies())->first(fn ($c): bool => $c->getName() === 'portal-theme');
        self::assertNotNull($theme);
        self::assertSame('light', $theme->getValue());

        // La page suivante porte l'attribut que la feuille de style lit.
        $this->withUnencryptedCookie('portal', $cookie)
            ->withUnencryptedCookie('portal-theme', 'light')
            ->get('/portal')
            ->assertOk()
            ->assertSee('data-theme="light"', false);
    }

    #[Test]
    public function le_theme_par_defaut_suit_le_systeme(): void
    {
        [$token, $projectId] = $this->project();
        $this->customer($projectId, 'AE0001');
        $this->plan($projectId);
        $this->subscription($projectId, 'AE0001');

        $cookie = $this->openSession($token, 'AE0001');

        // Aucun cookie : « auto » — la feuille suit `prefers-color-scheme`.
        $this->withUnencryptedCookie('portal', $cookie)->get('/portal')
            ->assertOk()
            ->assertSee('data-theme="auto"', false);
    }

    #[Test]
    public function le_theme_auto_oublie_le_choix_precedent(): void
    {
        [$token, $projectId] = $this->project();
        $this->customer($projectId, 'AE0001');
        $this->plan($projectId);
        $this->subscription($projectId, 'AE0001');

        $cookie = $this->openSession($token, 'AE0001');

        $response = $this->withUnencryptedCookie('portal', $cookie)->post('/portal/theme', [
            '_csrf' => $this->csrfOf($cookie),
            'theme' => 'auto',
            'return' => '/portal',
        ]);

        $response->assertRedirect('/portal');

        $theme = collect($response->headers->getCookies())->first(fn ($c): bool => $c->getName() === 'portal-theme');
        self::assertNotNull($theme);
        self::assertSame('', $theme->getValue());
    }

    #[Test]
    public function une_adresse_de_retour_etrangere_est_refusee(): void
    {
        [$token, $projectId] = $this->project();
        $this->customer($projectId, 'AE0001');
        $this->plan($projectId);
        $this->subscription($projectId, 'AE0001');

        $cookie = $this->openSession($token, 'AE0001');

        foreach (['https://evil.example/steal', '//evil.example/steal', 'javascript:alert(1)'] as $adresse) {
            $this->withUnencryptedCookie('portal', $cookie)->post('/portal/theme', [
                '_csrf' => $this->csrfOf($cookie),
                'theme' => 'light',
                'return' => $adresse,
            ])->assertRedirect('/portal');
        }
    }

    #[Test]
    public function une_page_introuvable_ne_repete_pas_l_adresse_demandee(): void
    {
        [$token, $projectId] = $this->project();
        $this->customer($projectId, 'AE0001');
        $this->plan($projectId);
        $this->subscription($projectId, 'AE0001');

        $cookie = $this->openSession($token, 'AE0001');

        // G-15 — la page qui répond « introuvable » ne doit rien dire de
        // l'adresse qui lui a été demandée : la réponse donnée pour une
        // ressource d'un autre client et celle donnée pour une ressource
        // qui n'a jamais existé doivent être la même, mot pour mot. Le
        // sélecteur de thème renvoie donc au tableau de bord, et l'adresse
        // demandée ne figure nulle part dans la page.
        $invoiceId = (string) Str::uuid();

        $this->withUnencryptedCookie('portal', $cookie)
            ->get('/portal/invoices/'.$invoiceId)
            ->assertNotFound()
            ->assertDontSee($invoiceId, false)
            ->assertSee('name="return" value="/portal"', false);
    }

    #[Test]
    public function un_theme_sans_jeton_anti_faux_est_refuse(): void
    {
        [$token, $projectId] = $this->project();
        $this->customer($projectId, 'AE0001');
        $this->plan($projectId);
        $this->subscription($projectId, 'AE0001');

        $cookie = $this->openSession($token, 'AE0001');

        // ADR-0134 §5 — la route est hors du groupe authentifié (la page
        // de connexion offre le thème), mais un client connecté porte le
        // jeton du portail : sans lui, la page est refusée.
        $this->withUnencryptedCookie('portal', $cookie)->post('/portal/theme', [
            '_csrf' => 'faux-jeton',
            'theme' => 'light',
            'return' => '/portal',
        ])->assertStatus(419);
    }

    // ------------------------------------------------------------------ helpers

    /**
     * @return array{0: string, 1: string}
     */
    private function project(): array
    {
        $organization = app(CreateOrganization::class)->create(new CreateOrganizationCommand('Org'), actor: 'service:test', correlationId: null);
        $project = app(CreateProject::class)->create(new CreateProjectCommand($organization->id, 'Projet'), actor: 'service:test', correlationId: null)->project;
        $issued = app(IssueApiKey::class)->issue(new IssueApiKeyCommand($project->id, ['portal:write']), actor: 'service:test', correlationId: null);

        return [$issued->plaintextToken, $project->id];
    }

    private function customer(string $projectId, string $ref): void
    {
        app(UpsertCustomer::class)->upsert(new UpsertCustomerCommand(
            projectId: $projectId, externalRef: $ref, displayName: 'Auto-école Soleil', email: null, phone: null,
            locale: 'fr', metadata: [], expectedVersion: null, actor: 'test', correlationId: null,
        ));
    }

    private function plan(string $projectId): void
    {
        app(CreatePlan::class)->create(new CreatePlanCommand(
            projectId: $projectId, code: 'pro', name: 'Pro', description: null, visibility: 'public',
            sortOrder: 0, actor: 'test', correlationId: null,
        ));
        $version = app(CreatePlanVersion::class)->createVersion(new CreatePlanVersionCommand(
            projectId: $projectId, planCode: 'pro', priceMinor: 25_000, currency: 'XAF', intervalUnit: 'month',
            intervalCount: 1, trialDays: 14, graceDays: 7, graceAccess: true,
            features: ['messages' => ['type' => 'limit', 'meter' => self::METER, 'limit' => 100, 'reset' => 'period', 'overage' => 'block']],
            actor: 'test', correlationId: null,
        ));
        app(PublishPlanVersion::class)->publish(new PublishPlanVersionCommand(
            projectId: $projectId, planCode: 'pro', version: $version->version, actor: 'test', correlationId: null,
        ));
    }

    private function subscription(string $projectId, string $ref, int $trialDays = 14): void
    {
        app(CreateSubscription::class)->create(new CreateSubscriptionCommand(
            projectId: $projectId, customerRef: $ref, planCode: 'pro', trialDays: $trialDays, startAt: null,
            idempotencyKey: 'sub-'.$ref, actor: 'test', correlationId: null,
        ));
    }

    private function catalogue(string $projectId, string $label = 'Pack de 50 messages'): void
    {
        app(ManageBillingSettings::class)->save(new SaveBillingSettingsCommand(
            projectId: $projectId,
            timezone: 'Africa/Douala',
            defaultCurrency: 'XAF',
            renewalLeadDays: 7,
            incompleteExpiryHours: 72,
            invoicePrefix: 'FACT',
            defaultTaxRateBps: 0,
            manualReceiptApprovalThresholdMinor: 0,
            meterMappings: [],
            refundFailedUsage: true,
            requireCustomerRef: false,
            actor: 'test',
            supplementPacks: [[
                'code' => 'pack-50',
                'meter' => self::METER,
                'quantity' => 50,
                'price_minor' => 250_000,
                'label' => $label,
            ]],
        ), AccessScope::platform());
    }

    /**
     * ADR-0134 §2 — les réglages du portail du projet.
     */
    private function portalSettings(string $projectId, bool $allowPlanChange): void
    {
        app(ManagePortalSettings::class)->save(new SavePortalSettingsCommand(
            projectId: $projectId,
            displayName: 'Espace client',
            logoUrl: null,
            primaryColor: '#2563eb',
            supportUrl: null,
            locale: 'fr',
            allowedReturnUrls: [],
            allowSelfCancel: false,
            allowPlanChange: $allowPlanChange,
            paymentChannels: [],
            actor: 'operator:77777777-7777-4777-8777-777777777777',
            correlationId: null,
        ), AccessScope::platform());
    }

    private function consume(string $projectId, string $ref, int $quantity): void
    {
        app(ConsumeUsage::class)->consume(new ConsumeUsageCommand(
            projectId: $projectId,
            customerRef: $ref,
            meter: self::METER,
            quantity: $quantity,
            idempotencyKey: 'usage-'.$ref.'-'.$quantity,
            source: 'api',
        ));
    }

    private function settle(string $projectId, string $invoiceId, int $amountMinor): void
    {
        $receipt = app(RecordManualReceipt::class)->record(new RecordManualReceiptCommand(
            projectId: $projectId,
            invoiceId: $invoiceId,
            method: 'bank_transfer',
            reference: 'VIR-2026-0001',
            amountMinor: $amountMinor,
            currency: 'XAF',
            receivedAt: '2026-11-02T08:00:00Z',
            recordedBy: '77777777-7777-4777-8777-777777777777',
            actor: 'operator:77777777-7777-4777-8777-777777777777',
            correlationId: null,
        ));

        if ($receipt->status === 'pending') {
            app(ApproveManualReceipt::class)->approve(new ApproveManualReceiptCommand(
                projectId: $projectId,
                receiptId: $receipt->id,
                approver: '77777777-7777-4777-8777-777777777777',
                approved: true,
                actor: 'operator:77777777-7777-4777-8777-777777777777',
                correlationId: null,
            ));
        }
    }

    private function limit(string $projectId): ?int
    {
        $view = app(GetEntitlements::class)->get(
            new GetEntitlementsCommand($projectId, 'AE0001'),
            AccessScope::platform(),
        );

        self::assertNotNull($view);

        foreach ($view->entitlements as $entitlement) {
            if ($entitlement->key === 'messages') {
                return $entitlement->limit;
            }
        }

        self::fail('The plan carries no feature named "messages".');
    }

    /**
     * Le client achète un pack : la facture qui en sort est la commande
     * qu'il peut abandonner.
     */
    private function buyPack(string $cookie): string
    {
        $this->withUnencryptedCookie('portal', $cookie)->post('/portal/packs', [
            '_csrf' => $this->csrfOf($cookie),
            'pack' => 'pack-50',
            'nonce' => $this->nonceOf($cookie),
        ])->assertRedirect();

        $invoiceId = DB::table('invoices')->latest('created_at')->value('id');
        self::assertIsString($invoiceId);

        return $invoiceId;
    }

    private function openSession(string $token, string $ref): string
    {
        $url = $this->jsonString($this->postJson('/v1/portal/sessions', ['customer_ref' => $ref, 'flow' => 'manage'], $this->auth($token))->assertStatus(201), 'url');
        $response = $this->get((string) parse_url($url, PHP_URL_PATH));
        $cookie = collect($response->headers->getCookies())->first(fn ($c): bool => $c->getName() === 'portal');

        return $cookie?->getValue() ?? '';
    }

    /**
     * @return array<string, string>
     */
    private function auth(string $token): array
    {
        return ['Authorization' => "Bearer {$token}"];
    }

    /**
     * @param \Illuminate\Testing\TestResponse<\Symfony\Component\HttpFoundation\Response> $response
     */
    private function jsonString($response, string $key): string
    {
        $value = $response->json($key);
        self::assertIsString($value);

        return $value;
    }

    /**
     * @param \Illuminate\Testing\TestResponse<\Symfony\Component\HttpFoundation\Response> $response
     */
    private function html($response): string
    {
        // Larastan models TestResponse's forwarded getContent() as static.
        $content = $response->getContent(); // @phpstan-ignore staticMethod.dynamicCall

        return is_string($content) ? $content : '';
    }

    private function csrfOf(string $cookie): string
    {
        $html = $this->html($this->withUnencryptedCookie('portal', $cookie)->get('/portal'));
        preg_match('/name="_csrf" value="([a-f0-9]+)"/', $html, $m);

        return $m[1] ?? '';
    }

    private function nonceOf(string $cookie): string
    {
        $html = $this->html($this->withUnencryptedCookie('portal', $cookie)->get('/portal/usage'));
        preg_match('/name="nonce" value="([a-f0-9]+)"/', $html, $m);

        return $m[1] ?? '';
    }
}
