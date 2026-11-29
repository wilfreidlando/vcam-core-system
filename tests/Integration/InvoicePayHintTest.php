<?php

declare(strict_types=1);

namespace Tests\Integration;

use Core\Billing\Contracts\InvoicePaymentView;
use Core\Billing\Contracts\PayInvoice;
use Core\Billing\Contracts\PayInvoiceCommand;
use Core\Billing\Contracts\PayInvoiceResult;
use Core\Identity\Contracts\CreateOrganization;
use Core\Identity\Contracts\CreateOrganizationCommand;
use Core\Identity\Contracts\CreateProject;
use Core\Identity\Contracts\CreateProjectCommand;
use Core\Identity\Contracts\IssueApiKey;
use Core\Identity\Contracts\IssueApiKeyCommand;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `POST /v1/invoices/{id}/pay` — the hint the payer is given.
 *
 * The two ids are not the same: the attempt that carries the payment
 * on the invoice (`payment.id`) and the payment itself
 * (`payment.payment_id`). The simulate route only knows the second
 * one. A hint that keeps a `{id}` placeholder sends the tester to a
 * `404 payment-not-found` — the hint must carry the real id.
 */
final class InvoicePayHintTest extends TestCase
{
    #[Test]
    public function the_hint_names_the_payment_to_simulate_and_not_the_attempt(): void
    {
        [$token, $projectId] = $this->project(['invoices:write']);

        $attemptId = '01a227f5-4201-7137-8963-e12361effea4';
        $paymentId = '01a227f5-41e7-73f2-bce5-bdf2766e39a5';

        $this->app->instance(PayInvoice::class, new class($attemptId, $paymentId, $projectId) implements PayInvoice
        {
            public function __construct(
                private readonly string $attemptId,
                private readonly string $paymentId,
                private readonly string $projectId,
            ) {}

            public function pay(PayInvoiceCommand $command): PayInvoiceResult
            {
                return new PayInvoiceResult(
                    payment: new InvoicePaymentView(
                        id: $this->attemptId,
                        invoiceId: $command->invoiceId,
                        projectId: $this->projectId,
                        paymentId: $this->paymentId,
                        status: 'pending',
                        amountMinor: 25_000,
                        currency: 'XAF',
                    ),
                    requiresAction: true,
                    actionHint: 'SIMULATEUR — aucun paiement réel. Simulez le résultat avec POST /v1/payments/{id}/simulate.',
                );
            }
        });

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Idempotency-Key' => 'hint-1',
        ])->postJson('/v1/invoices/01a227e5-fbcb-7386-84e4-4c201889bbef/pay', [
            'channel' => 'orange_money',
            'customer_phone_number' => '+237690000000',
        ]);

        $response->assertCreated();

        $hint = $this->jsonString($response, 'action_hint');

        self::assertStringContainsString('/v1/payments/'.$paymentId.'/simulate', $hint);
        self::assertStringNotContainsString('{id}', $hint);
        self::assertStringNotContainsString($attemptId, $hint);
    }

    #[Test]
    public function the_payment_id_is_at_the_top_level_of_the_answer(): void
    {
        [$token, $projectId] = $this->project(['invoices:write']);

        $attemptId = '01a227f5-4201-7137-8963-e12361effea4';
        $paymentId = '01a227f5-41e7-73f2-bce5-bdf2766e39a5';

        $this->app->instance(PayInvoice::class, new class($attemptId, $paymentId, $projectId) implements PayInvoice
        {
            public function __construct(
                private readonly string $attemptId,
                private readonly string $paymentId,
                private readonly string $projectId,
            ) {}

            public function pay(PayInvoiceCommand $command): PayInvoiceResult
            {
                return new PayInvoiceResult(
                    payment: new InvoicePaymentView(
                        id: $this->attemptId,
                        invoiceId: $command->invoiceId,
                        projectId: $this->projectId,
                        paymentId: $this->paymentId,
                        status: 'pending',
                        amountMinor: 25_000,
                        currency: 'XAF',
                    ),
                    requiresAction: true,
                    actionHint: 'Simulez avec POST /v1/payments/{id}/simulate.',
                    simulated: true,
                );
            }
        });

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Idempotency-Key' => 'top-level-1',
        ])->postJson('/v1/invoices/01a227e5-fbcb-7386-84e4-4c201889bbef/pay', [
            'channel' => 'orange_money',
            'customer_phone_number' => '+237690000000',
        ]);

        $response->assertCreated();

        // The payment itself, at the top level — no digging into
        // `payment.payment_id`.
        self::assertSame($paymentId, $response->json('payment_id'));
        // The attempt (the line on the invoice) stays distinguishable.
        self::assertSame($attemptId, $response->json('attempt_id'));
        self::assertSame($paymentId, $response->json('payment.payment_id'));
        self::assertSame($attemptId, $response->json('payment.id'));

        // ADR-0066 — the caller must know it is looking at a simulation,
        // which cannot be reconciled.
        self::assertTrue($response->json('simulated'));
        self::assertStringContainsString('cannot be reconciled', $this->jsonString($response, 'note'));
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
}
