<?php

declare(strict_types=1);

namespace Core\Billing\Tests\Integration;

use Core\Billing\Application\UseCase\AdvanceSubscriptionsUseCase;
use Core\Billing\Contracts\ApproveManualReceipt;
use Core\Billing\Contracts\ApproveManualReceiptCommand;
use Core\Billing\Contracts\CreatePlan;
use Core\Billing\Contracts\CreatePlanCommand;
use Core\Billing\Contracts\CreatePlanVersion;
use Core\Billing\Contracts\CreatePlanVersionCommand;
use Core\Billing\Contracts\CreateSubscription;
use Core\Billing\Contracts\CreateSubscriptionCommand;
use Core\Billing\Contracts\ManageBillingSettings;
use Core\Billing\Contracts\PublishPlanVersion;
use Core\Billing\Contracts\PublishPlanVersionCommand;
use Core\Billing\Contracts\RecordManualReceipt;
use Core\Billing\Contracts\RecordManualReceiptCommand;
use Core\Billing\Contracts\SaveBillingSettingsCommand;
use Core\Billing\Contracts\UpsertCustomer;
use Core\Billing\Contracts\UpsertCustomerCommand;
use Core\Support\Access\AccessScope;
use Core\Support\Clock;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use ReflectionObject;
use Tests\TestCase;

/**
 * ADR-0134 §4 — the order nobody paid for leaves no bill behind.
 *
 * An incomplete contract — one whose first invoice was never paid — ends
 * after `incomplete_expiry_hours`. Its invoice used to stay open: the
 * customer found a bill waiting on an order that no longer existed. The
 * invoice is now annulled with the contract.
 *
 * The scheduler never stops on a bill: when the money arrived in the
 * meantime, the annulment is impossible (it would be a refund) — but
 * since ADR-0136 §4 the receipt releases the contract, so the order is
 * no longer incomplete and the scheduler has nothing to expire.
 */
final class IncompleteOrderExpiryTest extends TestCase
{
    use RefreshDatabase;

    private const PROJECT = '33333333-3333-4333-8333-333333333333';

    private DateTimeImmutable $now;

    #[Test]
    public function la_facture_non_reglee_meurt_avec_le_contrat_incomplet(): void
    {
        $invoiceId = $this->incompleteOrder();

        // The deadline is passed.
        $this->windTo($this->now->modify('+2 hours'));

        app(AdvanceSubscriptionsUseCase::class)->advance();

        // The contract is gone…
        self::assertSame('expired', DB::table('subscriptions')->value('status'));

        // … and its invoice is annulled, not deleted: it keeps its
        // number (ADR-0094 §5) and its receivable leaves the ledger the
        // way it came (ADR-0073 §3).
        self::assertSame('void', DB::table('invoices')->where('id', $invoiceId)->value('status'));
        self::assertNotNull(DB::table('invoices')->where('id', $invoiceId)->value('voided_at'));
        self::assertSame(1, DB::table('event_outbox')->where('type', 'invoice.voided')->count());
    }

    #[Test]
    public function un_reglement_arrive_entre_temps_libere_le_contrat_avant_l_echeance(): void
    {
        $invoiceId = $this->incompleteOrder();

        // The money arrives before the deadline.
        $this->settle($invoiceId);

        // ADR-0136 §4 — the receipt settles the period the invoice
        // carries and releases the contract, exactly as the payment
        // online does. The contract is no longer an incomplete order:
        // it is a live one.
        self::assertSame('active', DB::table('subscriptions')->value('status'));

        $this->windTo($this->now->modify('+2 hours'));

        app(AdvanceSubscriptionsUseCase::class)->advance();

        // The scheduler leaves a released contract alone.
        self::assertSame('active', DB::table('subscriptions')->value('status'));

        // The invoice was paid: it is not annulled (that would be a
        // refund, ADR-0073 §3).
        self::assertSame('paid', DB::table('invoices')->where('id', $invoiceId)->value('status'));
        self::assertSame(0, DB::table('event_outbox')->where('type', 'invoice.voided')->count());
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->now = new DateTimeImmutable('2026-11-01T00:00:00Z');

        // ADR-0087 — the time is injected: the test drives the deadline
        // without waiting for it.
        $clock = new class($this->now) implements Clock
        {
            public function __construct(public DateTimeImmutable $moment) {}

            public function now(): DateTimeImmutable
            {
                return $this->moment;
            }
        };

        $this->app->bind(Clock::class, static fn (): Clock => $clock);
    }

    /**
     * ADR-0087 — the time is injected: the test drives the deadline
     * without waiting for it.
     */
    private function windTo(DateTimeImmutable $moment): void
    {
        $clock = $this->app->make(Clock::class);

        $property = (new ReflectionObject($clock))->getProperty('moment');
        $property->setValue($clock, $moment);
    }

    /**
     * A paid order nobody paid for: an incomplete contract and its open
     * invoice.
     */
    private function incompleteOrder(): string
    {
        app(ManageBillingSettings::class)->save(new SaveBillingSettingsCommand(
            projectId: self::PROJECT,
            timezone: 'Africa/Douala',
            defaultCurrency: 'XAF',
            renewalLeadDays: 7,
            incompleteExpiryHours: 1,
            invoicePrefix: 'FACT',
            defaultTaxRateBps: 0,
            manualReceiptApprovalThresholdMinor: 0,
            meterMappings: [],
            refundFailedUsage: true,
            requireCustomerRef: false,
            actor: 'test:billing',
        ), AccessScope::platform());

        app(CreatePlan::class)->create(new CreatePlanCommand(
            projectId: self::PROJECT, code: 'pro', name: 'Pro', description: null, visibility: 'public',
            sortOrder: 0, actor: 'test:billing', correlationId: null,
        ));

        $version = app(CreatePlanVersion::class)->createVersion(new CreatePlanVersionCommand(
            projectId: self::PROJECT, planCode: 'pro', priceMinor: 25_000, currency: 'XAF', intervalUnit: 'month',
            intervalCount: 1, trialDays: 0, graceDays: 7, graceAccess: true,
            features: ['messages' => ['type' => 'limit', 'meter' => 'whatsapp_messages', 'limit' => 100, 'reset' => 'period', 'overage' => 'block']],
            actor: 'test:billing', correlationId: null,
        ));

        app(PublishPlanVersion::class)->publish(new PublishPlanVersionCommand(
            projectId: self::PROJECT, planCode: 'pro', version: $version->version, actor: 'test:billing', correlationId: null,
        ));

        app(UpsertCustomer::class)->upsert(new UpsertCustomerCommand(
            projectId: self::PROJECT, externalRef: 'acme', displayName: 'ACME', email: null, phone: null,
            locale: 'fr', metadata: [], expectedVersion: null, actor: 'test:billing', correlationId: null,
        ));

        // No trial: the contract is born incomplete, waiting for its
        // first invoice to be paid (ADR-0072 §2).
        app(CreateSubscription::class)->create(new CreateSubscriptionCommand(
            projectId: self::PROJECT, customerRef: 'acme', planCode: 'pro', trialDays: 0, startAt: null,
            idempotencyKey: 'key-incomplete', actor: 'test:billing', correlationId: null,
        ));

        self::assertSame('incomplete', DB::table('subscriptions')->value('status'));

        $invoiceId = DB::table('invoices')->value('id');
        self::assertIsString($invoiceId);
        self::assertSame('open', DB::table('invoices')->where('id', $invoiceId)->value('status'));

        return $invoiceId;
    }

    private function settle(string $invoiceId): void
    {
        $receipt = app(RecordManualReceipt::class)->record(new RecordManualReceiptCommand(
            projectId: self::PROJECT,
            invoiceId: $invoiceId,
            method: 'bank_transfer',
            reference: 'VIR-2026-0001',
            amountMinor: 25_000,
            currency: 'XAF',
            receivedAt: '2026-11-01T00:30:00Z',
            recordedBy: '00000000-0000-4000-8000-000000000000',
            actor: 'operator:00000000-0000-4000-8000-000000000000',
            correlationId: null,
        ));

        if ($receipt->status === 'pending') {
            app(ApproveManualReceipt::class)->approve(new ApproveManualReceiptCommand(
                projectId: self::PROJECT,
                receiptId: $receipt->id,
                approver: '00000000-0000-4000-8000-000000000000',
                approved: true,
                actor: 'operator:00000000-0000-4000-8000-000000000000',
                correlationId: null,
            ));
        }
    }
}
