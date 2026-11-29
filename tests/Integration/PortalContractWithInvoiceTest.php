<?php

declare(strict_types=1);

namespace Tests\Integration;

use Core\Billing\Contracts\CreatePlan;
use Core\Billing\Contracts\CreatePlanCommand;
use Core\Billing\Contracts\CreatePlanVersion;
use Core\Billing\Contracts\CreatePlanVersionCommand;
use Core\Billing\Contracts\ListInvoices;
use Core\Billing\Contracts\ListInvoicesCommand;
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
use Core\Support\Access\AccessScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * ADR-0136 §1 and ADR-0137 §2 — a contract signed **outside** the
 * portal (console, public API, server-to-server session) comes with its
 * first invoice already issued.
 *
 * The portal must then show that bill — not offer a gesture that can only
 * be refused. Asking again for a bill the customer already has is not an
 * error either: he lands on it.
 */
final class PortalContractWithInvoiceTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_contract_that_already_has_its_invoice_shows_the_bill_instead_of_asking_for_one(): void
    {
        [$token, $projectId] = $this->project(['subscriptions:write', 'portal:write']);
        $this->customer($projectId, 'AE0001');
        $this->plan($projectId);

        // The contract is signed by the API: the invoice goes out with it.
        $response = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Idempotency-Key' => 'contract-1',
        ])->postJson('/v1/subscriptions', ['customer_ref' => 'AE0001', 'plan_code' => 'pro']);

        $response->assertCreated();
        $subscriptionId = $this->jsonString($response, 'id');

        $invoiceId = $this->invoiceOf($projectId);
        self::assertNotNull($invoiceId, 'the contract signed by the API carries its invoice.');

        $cookie = $this->portalCookie($token, 'AE0001');
        $csrf = $this->csrfOf($cookie);

        // The page shows the bill…
        $this->withUnencryptedCookie('portal', $cookie)
            ->get('/portal/subscriptions')
            ->assertOk()
            ->assertSee('Voir la facture')
            ->assertDontSee('Recevoir la facture');

        // …and the gesture lands on it instead of an error page.
        $this->withUnencryptedCookie('portal', $cookie)
            ->post('/portal/subscriptions/'.$subscriptionId.'/invoice', ['_csrf' => $csrf])
            ->assertRedirect('/portal/invoices/'.$invoiceId);
    }

    #[Test]
    public function a_contract_without_any_invoice_still_asks_for_one(): void
    {
        [$token, $projectId] = $this->project(['portal:write']);
        $this->customer($projectId, 'AE0001');
        $this->plan($projectId);

        // A contract signed **in** the portal: no invoice, no number, no
        // receivable (ADR-0136 §1).
        $cookie = $this->portalCookie($token, 'AE0001');
        $csrf = $this->csrfOf($cookie);
        $nonce = $this->nonce($cookie);

        $this->withUnencryptedCookie('portal', $cookie)
            ->post('/portal/plans/pro/subscribe', ['_csrf' => $csrf, 'nonce' => $nonce])
            ->assertRedirect('/portal/subscriptions');

        $page = $this->withUnencryptedCookie('portal', $cookie)->get('/portal/subscriptions');
        $page->assertOk()->assertSee('Recevoir la facture')->assertDontSee('Voir la facture');
    }

    private function invoiceOf(string $projectId): ?string
    {
        $page = app(ListInvoices::class)->list(new ListInvoicesCommand($projectId, 'AE0001'), AccessScope::forProject($projectId));

        foreach ($page->items as $invoice) {
            if ($invoice->subscriptionId !== null && $invoice->status !== 'draft') {
                return $invoice->id;
            }
        }

        return null;
    }

    private function csrfOf(string $cookie): string
    {
        $html = $this->html($this->withUnencryptedCookie('portal', $cookie)->get('/portal'));
        preg_match('/name="_csrf" value="([a-f0-9]+)"/', $html, $found);

        return $found[1] ?? '';
    }

    private function nonce(string $cookie): string
    {
        $html = $this->html($this->withUnencryptedCookie('portal', $cookie)->get('/portal/plans')->assertOk());
        preg_match('/name="nonce" value="([^"]+)"/', $html, $found);

        return $found[1] ?? '';
    }

    /**
     * @param \Illuminate\Testing\TestResponse<\Symfony\Component\HttpFoundation\Response> $response
     */
    private function html($response): string
    {
        // @phpstan-ignore-next-line — TestResponse::getContent() is a dynamic proxy to the underlying Symfony Response.
        $content = $response->getContent();

        return is_string($content) ? $content : '';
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
     * @param list<string> $scopes
     * @return array{0: string, 1: string}
     */
    private function project(array $scopes): array
    {
        $organization = app(CreateOrganization::class)->create(new CreateOrganizationCommand('Org'), actor: 'service:test', correlationId: null);
        $project = app(CreateProject::class)->create(new CreateProjectCommand($organization->id, 'Projet'), actor: 'service:test', correlationId: null)->project;
        $issued = app(IssueApiKey::class)->issue(new IssueApiKeyCommand($project->id, $scopes), actor: 'service:test', correlationId: null);

        return [$issued->plaintextToken, $project->id];
    }

    private function customer(string $projectId, string $ref): void
    {
        app(UpsertCustomer::class)->upsert(new UpsertCustomerCommand(
            projectId: $projectId, externalRef: $ref, displayName: 'Soleil', email: null, phone: null,
            locale: 'fr', metadata: [], expectedVersion: null, actor: 'test', correlationId: null,
        ));
    }

    private function plan(string $projectId, string $code = 'pro'): void
    {
        app(CreatePlan::class)->create(new CreatePlanCommand(
            projectId: $projectId, code: $code, name: ucfirst($code), description: null, visibility: 'public',
            sortOrder: 0, actor: 'test', correlationId: null,
        ));
        $version = app(CreatePlanVersion::class)->createVersion(new CreatePlanVersionCommand(
            projectId: $projectId, planCode: $code, priceMinor: 25_000, currency: 'XAF', intervalUnit: 'month',
            intervalCount: 1, trialDays: 0, graceDays: 7, graceAccess: true, features: [],
            actor: 'test', correlationId: null,
        ));
        app(PublishPlanVersion::class)->publish(new PublishPlanVersionCommand(
            projectId: $projectId, planCode: $code, version: $version->version, actor: 'test', correlationId: null,
        ));
    }

    private function portalCookie(string $token, string $ref): string
    {
        $url = $this->jsonString($this->postJson('/v1/portal/sessions', ['customer_ref' => $ref], ['Authorization' => "Bearer {$token}"])->assertStatus(201), 'url');
        $response = $this->get((string) parse_url($url, PHP_URL_PATH));
        $cookie = collect($response->headers->getCookies())->first(fn ($c): bool => $c->getName() === 'portal');

        return $cookie?->getValue() ?? '';
    }
}
