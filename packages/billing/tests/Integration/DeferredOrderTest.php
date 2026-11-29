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
use Core\Billing\Contracts\IssueSubscriptionInvoice;
use Core\Billing\Contracts\IssueSubscriptionInvoiceCommand;
use Core\Billing\Contracts\ManageBillingSettings;
use Core\Billing\Contracts\PublishPlanVersion;
use Core\Billing\Contracts\PublishPlanVersionCommand;
use Core\Billing\Contracts\RecordManualReceipt;
use Core\Billing\Contracts\RecordManualReceiptCommand;
use Core\Billing\Contracts\SaveBillingSettingsCommand;
use Core\Billing\Contracts\UpsertCustomer;
use Core\Billing\Contracts\UpsertCustomerCommand;
use Core\Billing\Domain\Exception\InvalidSubscriptionTransition;
use Core\Support\Access\AccessScope;
use Core\Support\Clock;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use ReflectionObject;
use stdClass;
use Tests\TestCase;

/**
 * ADR-0136 — the click of a customer is not an order.
 *
 * A contract signed from the portal is born **without a period, without
 * an invoice, without a number and without a receivable**: nobody has
 * asked to be billed yet. The invoice comes when the customer asks for
 * it, and the period it buys starts **the day the money arrives**
 * (ADR-0137 §1) — not the day the invoice is issued.
 *
 * The receivable — the ledger account `customer_receivable:<client>` —
 * is the proof of the whole thing: it appears with the issuance and it
 * disappears with the settlement.
 */
final class DeferredOrderTest extends TestCase
{
    use RefreshDatabase;

    private const PROJECT = '44444444-4444-4444-8444-444444444444';

    private const PRICE = 25_000;

    private const TAX_BPS = 1_000;

    private DateTimeImmutable $now;

    #[Test]
    public function un_clic_ne_cree_ni_facture_ni_nombre_ni_creance(): void
    {
        $this->prepare();

        $subscription = app(CreateSubscription::class)->create(new CreateSubscriptionCommand(
            projectId: self::PROJECT,
            customerRef: 'acme',
            planCode: 'pro',
            trialDays: 0,
            startAt: null,
            idempotencyKey: 'key-deferred',
            actor: 'test:billing',
            correlationId: null,
            // ADR-0136 §1 — the portal signs a contract for a customer
            // who has only clicked.
            issueFirstInvoice: false,
        ));

        // The contract exists — the order is recorded…
        self::assertSame('incomplete', $subscription->status);
        self::assertNull($subscription->currentPeriodId);

        // … but it has no period, no invoice, no number.
        self::assertSame(0, DB::table('subscription_periods')->count());
        self::assertSame(0, DB::table('invoices')->count());
        self::assertSame(0, DB::table('invoice_lines')->count());

        // And, above all, **no receivable**: the client owes nothing
        // for an order nobody confirmed (ADR-0073 §3).
        self::assertSame([], $this->receivableEntries());
        self::assertSame(0, DB::table('ledger_accounts')->where('kind', 'customer_receivable')->count());
    }

    #[Test]
    public function la_facture_demandee_n_ouvre_la_periode_quau_paiement(): void
    {
        $subscriptionId = $this->pendingOrder();

        $anchorBefore = DB::table('subscriptions')->where('id', $subscriptionId)->value('anchor_at');

        $invoice = app(IssueSubscriptionInvoice::class)->issue(new IssueSubscriptionInvoiceCommand(
            projectId: self::PROJECT,
            subscriptionId: $subscriptionId,
            actor: 'customer:acme',
            correlationId: null,
        ));

        // The invoice is out: it has a number and it is open (ADR-0094 §6).
        self::assertNotNull($invoice->number);
        self::assertSame('open', $invoice->status);

        // ADR-0137 §2 — the invoice is issued **without a period**: the
        // window it buys opens the day the money arrives, and it does
        // not exist yet.
        self::assertNull($invoice->periodId);
        self::assertSame(0, DB::table('subscription_periods')->count());
        self::assertNull(DB::table('invoices')->where('id', $invoice->id)->value('period_id'));
        self::assertNull(DB::table('subscriptions')->where('id', $subscriptionId)->value('current_period_id'));

        // The line names the **duration** it buys, never a window it
        // cannot keep (ADR-0137 §2).
        $description = DB::table('invoice_lines')->where('invoice_id', $invoice->id)->value('description');
        self::assertSame('Abonnement pro — 1 mois', $description);
        self::assertNull(DB::table('invoice_lines')->where('invoice_id', $invoice->id)->value('period_start'));
        self::assertNull(DB::table('invoice_lines')->where('invoice_id', $invoice->id)->value('period_end'));

        // ADR-0137 §3 — the invoice falls due when the order does: the
        // two clocks are one (the project says 24 h here).
        self::assertSame(
            '2026-11-02 00:00:00+00',
            DB::table('invoices')->where('id', $invoice->id)->value('due_at'),
        );

        // The anchor has not moved: the contract is not running yet.
        self::assertSame(
            $anchorBefore,
            DB::table('subscriptions')->where('id', $subscriptionId)->value('anchor_at'),
        );

        // The receivable enters the ledger with the issuance: débit
        // `customer_receivable:<client>` / crédit `revenue`
        // (ADR-0073 §3).
        $entries = $this->receivableEntries();
        self::assertCount(1, $entries);
        self::assertSame('debit', $entries[0]->direction);
        self::assertIsNumeric($entries[0]->amount_minor);
        self::assertSame($invoice->totalMinor, (int) $entries[0]->amount_minor);
    }

    #[Test]
    public function le_paiement_ouvre_la_premiere_periode_au_jour_de_l_argent(): void
    {
        $subscriptionId = $this->pendingOrder();

        $invoice = app(IssueSubscriptionInvoice::class)->issue(new IssueSubscriptionInvoiceCommand(
            projectId: self::PROJECT,
            subscriptionId: $subscriptionId,
            actor: 'customer:acme',
            correlationId: null,
        ));

        // The customer hands the money over at the agency, at half past
        // eight in the morning.
        $this->settle($invoice->id, $invoice->totalMinor);

        // ADR-0137 §1 — the first period opens **the day the money
        // arrived**, not the day the invoice was issued: the service
        // begins with the payment.
        $period = DB::table('subscription_periods')->first();
        self::assertNotNull($period);
        self::assertSame('2026-11-01 00:30:00+00', $period->starts_at);
        self::assertSame('2026-12-01 00:30:00+00', $period->ends_at);
        self::assertSame('paid', $period->kind);
        self::assertSame('current', $period->state);
        self::assertIsNumeric($period->seq);
        self::assertSame(1, (int) $period->seq);
        self::assertSame($invoice->id, $period->invoice_id);

        // The contract runs: it carries the period, it is `active`, and
        // its anchor is the day the money arrived (ADR-0071 §4).
        self::assertSame(
            $period->id,
            DB::table('subscriptions')->where('id', $subscriptionId)->value('current_period_id'),
        );
        self::assertSame('active', DB::table('subscriptions')->where('id', $subscriptionId)->value('status'));
        self::assertSame(
            '2026-11-01 00:30:00+00',
            DB::table('subscriptions')->where('id', $subscriptionId)->value('anchor_at'),
        );

        // The invoice names the period it opened.
        self::assertSame(
            $period->id,
            DB::table('invoices')->where('id', $invoice->id)->value('period_id'),
        );
    }

    #[Test]
    public function une_seconde_demande_est_refusee(): void
    {
        $subscriptionId = $this->pendingOrder();

        app(IssueSubscriptionInvoice::class)->issue(new IssueSubscriptionInvoiceCommand(
            projectId: self::PROJECT,
            subscriptionId: $subscriptionId,
            actor: 'customer:acme',
            correlationId: null,
        ));

        // The invoice is already out: asking again is refused, and it
        // writes nothing.
        $this->expectException(InvalidSubscriptionTransition::class);

        try {
            app(IssueSubscriptionInvoice::class)->issue(new IssueSubscriptionInvoiceCommand(
                projectId: self::PROJECT,
                subscriptionId: $subscriptionId,
                actor: 'customer:acme',
                correlationId: null,
            ));
        } finally {
            self::assertSame(1, DB::table('invoices')->count());
            // The period is born from the money, not from the request:
            // there is still none (ADR-0137 §1).
            self::assertSame(0, DB::table('subscription_periods')->count());
            self::assertCount(1, $this->receivableEntries());
        }
    }

    #[Test]
    public function la_facture_d_abonnement_porte_le_taux_du_projet(): void
    {
        $subscriptionId = $this->pendingOrder();

        $invoice = app(IssueSubscriptionInvoice::class)->issue(new IssueSubscriptionInvoiceCommand(
            projectId: self::PROJECT,
            subscriptionId: $subscriptionId,
            actor: 'customer:acme',
            correlationId: null,
        ));

        // ADR-0136 §5 — the line takes the default rate of the project,
        // as every other line does (ADR-0094 §4).
        $taxRateBps = DB::table('invoice_lines')->value('tax_rate_bps');
        self::assertIsNumeric($taxRateBps);
        self::assertSame(self::TAX_BPS, (int) $taxRateBps);
        self::assertSame(2_500, $invoice->taxMinor);
        self::assertSame(self::PRICE + 2_500, $invoice->totalMinor);
    }

    #[Test]
    public function le_recu_hors_ligne_libere_le_contrat_et_solde_la_creance(): void
    {
        $subscriptionId = $this->pendingOrder();

        $invoice = app(IssueSubscriptionInvoice::class)->issue(new IssueSubscriptionInvoiceCommand(
            projectId: self::PROJECT,
            subscriptionId: $subscriptionId,
            actor: 'customer:acme',
            correlationId: null,
        ));

        // The money arrives at the agency.
        $this->settle($invoice->id, $invoice->totalMinor);

        // ADR-0136 §4 — the receipt settles the period and releases the
        // contract, exactly as the payment online does.
        self::assertSame('paid', DB::table('invoices')->where('id', $invoice->id)->value('status'));
        self::assertSame('active', DB::table('subscriptions')->where('id', $subscriptionId)->value('status'));
        self::assertSame('current', DB::table('subscription_periods')->value('state'));
        self::assertNotNull(DB::table('subscription_periods')->value('paid_at'));

        // The receivable is balanced: the collection cancels it.
        $entries = $this->receivableEntries();
        self::assertCount(2, $entries);
        self::assertSame(
            ['credit', 'debit'],
            collect($entries)->pluck('direction')->sort()->values()->all(),
        );
        self::assertIsNumeric($entries[0]->amount_minor);
        self::assertIsNumeric($entries[1]->amount_minor);
        self::assertSame(
            (int) $entries[0]->amount_minor,
            (int) $entries[1]->amount_minor,
        );

        // The scheduler leaves a released contract alone.
        $this->windTo($this->now->modify('+2 hours'));
        app(AdvanceSubscriptionsUseCase::class)->advance();

        self::assertSame('active', DB::table('subscriptions')->where('id', $subscriptionId)->value('status'));
    }

    #[Test]
    public function une_commande_en_attente_expire_sans_laisser_de_derriere(): void
    {
        $subscriptionId = $this->pendingOrder();

        // Nobody asked for a bill: the order dies on its own, once its
        // deadline is passed (ADR-0072 §2).
        $this->windTo($this->now->modify('+25 hours'));

        app(AdvanceSubscriptionsUseCase::class)->advance();

        self::assertSame('expired', DB::table('subscriptions')->where('id', $subscriptionId)->value('status'));

        // It leaves nothing behind: no invoice to void, no receivable to
        // counter-pass, no number spent.
        self::assertSame(0, DB::table('invoices')->count());
        self::assertSame([], $this->receivableEntries());
        self::assertSame(0, DB::table('event_outbox')->where('type', 'invoice.voided')->count());
    }

    #[Test]
    public function la_commande_non_payee_expire_a_l_echeance_de_sa_facture_et_l_annule(): void
    {
        $subscriptionId = $this->pendingOrder();

        $invoice = app(IssueSubscriptionInvoice::class)->issue(new IssueSubscriptionInvoiceCommand(
            projectId: self::PROJECT,
            subscriptionId: $subscriptionId,
            actor: 'customer:acme',
            correlationId: null,
        ));

        // Before the deadline, the order waits: it is not yet dead.
        $this->windTo($this->now->modify('+23 hours'));
        app(AdvanceSubscriptionsUseCase::class)->advance();

        self::assertSame('incomplete', DB::table('subscriptions')->where('id', $subscriptionId)->value('status'));
        self::assertSame('open', DB::table('invoices')->where('id', $invoice->id)->value('status'));

        // ADR-0137 §3 — at the deadline of its bill, the order dies and
        // the bill dies with it: the client who never had the service
        // owes nothing.
        $this->windTo($this->now->modify('+24 hours'));
        app(AdvanceSubscriptionsUseCase::class)->advance();

        self::assertSame('expired', DB::table('subscriptions')->where('id', $subscriptionId)->value('status'));
        self::assertSame('void', DB::table('invoices')->where('id', $invoice->id)->value('status'));
        self::assertSame(0, DB::table('subscription_periods')->count());

        // The receivable leaves the ledger the way it came: the counter
        // passation of the annulment (ADR-0073 §3).
        $entries = $this->receivableEntries();
        self::assertCount(2, $entries);
        self::assertSame(
            ['credit', 'debit'],
            collect($entries)->pluck('direction')->sort()->values()->all(),
        );
        self::assertIsNumeric($entries[0]->amount_minor);
        self::assertIsNumeric($entries[1]->amount_minor);
        self::assertSame((int) $entries[0]->amount_minor, (int) $entries[1]->amount_minor);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->now = new DateTimeImmutable('2026-11-01T00:00:00Z');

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
     * ADR-0087 — the time is injected: the test drives the clock
     * without waiting for it.
     */
    private function windTo(DateTimeImmutable $moment): void
    {
        $clock = $this->app->make(Clock::class);

        $property = (new ReflectionObject($clock))->getProperty('moment');
        $property->setValue($clock, $moment);
    }

    /**
     * The entries of the receivable of the customer — the account
     * `customer_receivable:<client>` of the project (ADR-0073 §3).
     *
     * @return list<stdClass>
     */
    private function receivableEntries(): array
    {
        return array_values(DB::table('ledger_entries')
            ->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_entries.account_id')
            ->where('ledger_accounts.project_id', self::PROJECT)
            ->where('ledger_accounts.kind', 'customer_receivable')
            ->select('ledger_entries.direction', 'ledger_entries.amount_minor')
            ->orderBy('ledger_entries.id')
            ->get()
            ->all());
    }

    /**
     * The project, its offer and its customer — with a tax rate, so
     * that the invoice of the contract shows it (ADR-0136 §5).
     */
    private function prepare(): void
    {
        app(ManageBillingSettings::class)->save(new SaveBillingSettingsCommand(
            projectId: self::PROJECT,
            timezone: 'Africa/Douala',
            defaultCurrency: 'XAF',
            renewalLeadDays: 7,
            incompleteExpiryHours: 24,
            invoicePrefix: 'FACT',
            defaultTaxRateBps: self::TAX_BPS,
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
            projectId: self::PROJECT, planCode: 'pro', priceMinor: self::PRICE, currency: 'XAF', intervalUnit: 'month',
            intervalCount: 1, trialDays: 0, graceDays: 7, graceAccess: true, features: [],
            actor: 'test:billing', correlationId: null,
        ));

        app(PublishPlanVersion::class)->publish(new PublishPlanVersionCommand(
            projectId: self::PROJECT, planCode: 'pro', version: $version->version, actor: 'test:billing', correlationId: null,
        ));

        app(UpsertCustomer::class)->upsert(new UpsertCustomerCommand(
            projectId: self::PROJECT, externalRef: 'acme', displayName: 'ACME', email: null, phone: null,
            locale: 'fr', metadata: [], expectedVersion: null, actor: 'test:billing', correlationId: null,
        ));
    }

    /**
     * A contract born from a click: incomplete, without a period and
     * without an invoice (ADR-0136 §1).
     */
    private function pendingOrder(): string
    {
        $this->prepare();

        $subscription = app(CreateSubscription::class)->create(new CreateSubscriptionCommand(
            projectId: self::PROJECT, customerRef: 'acme', planCode: 'pro', trialDays: 0, startAt: null,
            idempotencyKey: 'key-deferred-'.uniqid(), actor: 'test:billing', correlationId: null,
            issueFirstInvoice: false,
        ));

        return $subscription->id;
    }

    private function settle(string $invoiceId, int $amountMinor): void
    {
        $receipt = app(RecordManualReceipt::class)->record(new RecordManualReceiptCommand(
            projectId: self::PROJECT,
            invoiceId: $invoiceId,
            method: 'bank_transfer',
            reference: 'VIR-2026-0001',
            amountMinor: $amountMinor,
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
