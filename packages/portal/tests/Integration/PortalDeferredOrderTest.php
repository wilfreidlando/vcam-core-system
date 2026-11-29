<?php

declare(strict_types=1);

namespace Core\Portal\Tests\Integration;

use Core\Billing\Contracts\CreatePlan;
use Core\Billing\Contracts\CreatePlanCommand;
use Core\Billing\Contracts\CreatePlanVersion;
use Core\Billing\Contracts\CreatePlanVersionCommand;
use Core\Billing\Contracts\PublishPlanVersion;
use Core\Billing\Contracts\PublishPlanVersionCommand;
use Core\Billing\Contracts\UpsertCustomer;
use Core\Billing\Contracts\UpsertCustomerCommand;
use Core\Identity\Contracts\CreateOrganization;
use Core\Identity\Contracts\CreateOrganizationCommand;
use Core\Identity\Contracts\CreateProject;
use Core\Identity\Contracts\CreateProjectCommand;
use Core\Identity\Contracts\IssueApiKey;
use Core\Identity\Contracts\IssueApiKeyCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * ADR-0136 — the click of the customer is not a debt.
 *
 * What the portal must show, gesture after gesture:
 *
 *  1. « Souscrire » records an **order**: no invoice, no number, no
 *     receivable, no amount due — the customer may have clicked only to
 *     see how it works;
 *  2. « Recevoir la facture » is the gesture that issues the bill — and
 *     the period it buys starts **the day the customer pays**
 *     (ADR-0137 §1), not the day he asked for the bill;
 *  3. « Annuler la commande » closes the order without leaving anything
 *     behind.
 */
final class PortalDeferredOrderTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function la_souscription_n_emet_aucune_facture(): void
    {
        [$token, $projectId] = $this->project();
        $this->customer($projectId, 'AE0001');
        $this->plan($projectId);

        $cookie = $this->openSession($token, 'AE0001');

        $this->withUnencryptedCookie('portal', $cookie)->post('/portal/plans/pro/subscribe', [
            '_csrf' => $this->csrfOf($cookie),
            'nonce' => $this->nonceOf($cookie),
        ])->assertRedirect('/portal/subscriptions');

        // The order exists…
        self::assertSame(1, DB::table('subscriptions')->count());
        self::assertSame('incomplete', DB::table('subscriptions')->value('status'));
        self::assertNull(DB::table('subscriptions')->value('current_period_id'));

        // … and it carries nothing: no period, no invoice, no line, no
        // number (ADR-0136 §1).
        self::assertSame(0, DB::table('subscription_periods')->count());
        self::assertSame(0, DB::table('invoices')->count());
        self::assertSame(0, DB::table('invoice_lines')->count());

        // Above all: **no receivable**. Nobody owes anything for an
        // order nobody confirmed (ADR-0073 §3).
        self::assertSame(0, DB::table('ledger_accounts')->where('kind', 'customer_receivable')->count());

        // The portal says it: the order waits for the customer's request.
        $this->withUnencryptedCookie('portal', $cookie)->get('/portal/subscriptions')
            ->assertOk()
            ->assertSee('Recevoir la facture', false)
            ->assertSee('Annuler la commande', false);

        // And the invoices page stays empty.
        $this->withUnencryptedCookie('portal', $cookie)->get('/portal/invoices')
            ->assertOk()
            ->assertSee('Aucune facture', false);
    }

    #[Test]
    public function le_client_demande_sa_facture_elle_est_emise(): void
    {
        [$token, $projectId] = $this->project();
        $this->customer($projectId, 'AE0001');
        $this->plan($projectId);

        $cookie = $this->openSession($token, 'AE0001');

        $this->withUnencryptedCookie('portal', $cookie)->post('/portal/plans/pro/subscribe', [
            '_csrf' => $this->csrfOf($cookie),
            'nonce' => $this->nonceOf($cookie),
        ])->assertRedirect('/portal/subscriptions');

        $subscriptionId = DB::table('subscriptions')->value('id');
        self::assertIsString($subscriptionId);

        // ADR-0136 §2 — the customer asks for his bill: the invoice is
        // issued.
        $response = $this->withUnencryptedCookie('portal', $cookie)
            ->post('/portal/subscriptions/'.$subscriptionId.'/invoice', ['_csrf' => $this->csrfOf($cookie)]);

        $invoiceId = DB::table('invoices')->value('id');
        self::assertIsString($invoiceId);
        $response->assertRedirect('/portal/invoices/'.$invoiceId);

        self::assertSame('open', DB::table('invoices')->where('id', $invoiceId)->value('status'));
        self::assertNotNull(DB::table('invoices')->where('id', $invoiceId)->value('number'));

        // ADR-0137 §1, §2 — the invoice is issued **without a period**:
        // the window it buys opens the day the customer pays, not the
        // day he asked for the bill.
        self::assertNull(DB::table('invoices')->where('id', $invoiceId)->value('period_id'));
        self::assertSame(0, DB::table('subscription_periods')->count());
        self::assertNull(DB::table('subscriptions')->where('id', $subscriptionId)->value('current_period_id'));

        // The receivable exists now: the customer owes what he asked to
        // be billed (ADR-0073 §3).
        self::assertSame(1, DB::table('ledger_accounts')->where('kind', 'customer_receivable')->count());

        // The document is there, and it offers the payment.
        $this->withUnencryptedCookie('portal', $cookie)->get('/portal/invoices/'.$invoiceId)
            ->assertOk()
            ->assertSee('Payer cette facture', false);
    }

    #[Test]
    public function le_client_abandonne_sa_commande_avant_elle_d_ait_une_facture(): void
    {
        [$token, $projectId] = $this->project();
        $this->customer($projectId, 'AE0001');
        $this->plan($projectId);

        $cookie = $this->openSession($token, 'AE0001');

        $this->withUnencryptedCookie('portal', $cookie)->post('/portal/plans/pro/subscribe', [
            '_csrf' => $this->csrfOf($cookie),
            'nonce' => $this->nonceOf($cookie),
        ])->assertRedirect('/portal/subscriptions');

        $subscriptionId = DB::table('subscriptions')->value('id');
        self::assertIsString($subscriptionId);

        // ADR-0136 §3 — the customer abandons his order.
        $this->withUnencryptedCookie('portal', $cookie)
            ->post('/portal/subscriptions/'.$subscriptionId.'/abandon', ['_csrf' => $this->csrfOf($cookie)])
            ->assertRedirect('/portal/subscriptions');

        self::assertSame('canceled', DB::table('subscriptions')->where('id', $subscriptionId)->value('status'));

        // Nothing to counter-pass: no invoice ever left.
        self::assertSame(0, DB::table('invoices')->count());
        self::assertSame(0, DB::table('ledger_accounts')->where('kind', 'customer_receivable')->count());
        self::assertSame(0, DB::table('event_outbox')->where('type', 'invoice.voided')->count());

        // And the customer is free again: he may subscribe once more,
        // without waiting for the deadline (ADR-0134 §4).
        $this->withUnencryptedCookie('portal', $cookie)->post('/portal/plans/pro/subscribe', [
            '_csrf' => $this->csrfOf($cookie),
            'nonce' => $this->nonceOf($cookie),
        ])->assertRedirect('/portal/subscriptions');

        self::assertSame(2, DB::table('subscriptions')->count());
        self::assertSame(1, DB::table('subscriptions')->where('status', 'canceled')->count());
        self::assertSame(1, DB::table('subscriptions')->where('status', 'incomplete')->count());
    }

    #[Test]
    public function la_facture_d_un_autre_client_est_introuvable(): void
    {
        [$token, $projectId] = $this->project();
        $this->customer($projectId, 'AE0001');
        $this->customer($projectId, 'AE0002');
        $this->plan($projectId);

        $cookie = $this->openSession($token, 'AE0001');
        $otherCookie = $this->openSession($token, 'AE0002');

        // The order of another customer, of the same project.
        $this->withUnencryptedCookie('portal', $otherCookie)->post('/portal/plans/pro/subscribe', [
            '_csrf' => $this->csrfOf($otherCookie),
            'nonce' => $this->nonceOf($otherCookie),
        ])->assertRedirect('/portal/subscriptions');

        $foreignId = DB::table('subscriptions')->value('id');
        self::assertIsString($foreignId);

        // G-15 — a mutation answers 422, and the answer for a resource
        // of another customer is **the same** as the answer for an
        // identifier nobody ever had: byte for byte.
        $foreign = $this->withUnencryptedCookie('portal', $cookie)
            ->post('/portal/subscriptions/'.$foreignId.'/invoice', ['_csrf' => $this->csrfOf($cookie)])
            ->assertStatus(422);

        $unknown = $this->withUnencryptedCookie('portal', $cookie)
            ->post('/portal/subscriptions/'.Str::uuid().'/invoice', ['_csrf' => $this->csrfOf($cookie)])
            ->assertStatus(422);

        self::assertSame($this->html($unknown), $this->html($foreign));

        // Nothing was written for anyone.
        self::assertSame(0, DB::table('invoices')->count());
        self::assertNull(DB::table('subscriptions')->where('id', $foreignId)->value('current_period_id'));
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

    /**
     * A **paying** offer: no trial, so the contract waits for a bill
     * (ADR-0072 §2).
     */
    private function plan(string $projectId): void
    {
        app(CreatePlan::class)->create(new CreatePlanCommand(
            projectId: $projectId, code: 'pro', name: 'Pro', description: null, visibility: 'public',
            sortOrder: 0, actor: 'test', correlationId: null,
        ));
        $version = app(CreatePlanVersion::class)->createVersion(new CreatePlanVersionCommand(
            projectId: $projectId, planCode: 'pro', priceMinor: 25_000, currency: 'XAF', intervalUnit: 'month',
            intervalCount: 1, trialDays: 0, graceDays: 7, graceAccess: true, features: [],
            actor: 'test', correlationId: null,
        ));
        app(PublishPlanVersion::class)->publish(new PublishPlanVersionCommand(
            projectId: $projectId, planCode: 'pro', version: $version->version, actor: 'test', correlationId: null,
        ));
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
        $html = $this->html($this->withUnencryptedCookie('portal', $cookie)->get('/portal/plans'));
        preg_match('/name="nonce" value="([a-f0-9]+)"/', $html, $m);

        return $m[1] ?? '';
    }
}
