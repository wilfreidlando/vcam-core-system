<?php

declare(strict_types=1);

namespace Core\Billing\Tests\Integration;

use Core\Billing\Application\UseCase\AdvanceSubscriptionsUseCase;
use Core\Billing\Contracts\ApproveManualReceipt;
use Core\Billing\Contracts\ApproveManualReceiptCommand;
use Core\Billing\Contracts\ChangeSubscriptionPlan;
use Core\Billing\Contracts\ChangeSubscriptionPlanCommand;
use Core\Billing\Contracts\ConfirmSubscriptionPeriodPayment;
use Core\Billing\Contracts\ConfirmSubscriptionPeriodPaymentCommand;
use Core\Billing\Contracts\CreatePlan;
use Core\Billing\Contracts\CreatePlanCommand;
use Core\Billing\Contracts\CreatePlanVersion;
use Core\Billing\Contracts\CreatePlanVersionCommand;
use Core\Billing\Contracts\CreateSubscription;
use Core\Billing\Contracts\CreateSubscriptionCommand;
use Core\Billing\Contracts\EraseCustomer;
use Core\Billing\Contracts\EraseCustomerCommand;
use Core\Billing\Contracts\GetSubscription;
use Core\Billing\Contracts\GetSubscriptionCommand;
use Core\Billing\Contracts\PauseSubscription;
use Core\Billing\Contracts\PauseSubscriptionCommand;
use Core\Billing\Contracts\PublishPlanVersion;
use Core\Billing\Contracts\PublishPlanVersionCommand;
use Core\Billing\Contracts\RecordManualReceipt;
use Core\Billing\Contracts\RecordManualReceiptCommand;
use Core\Billing\Contracts\ResumeSubscription;
use Core\Billing\Contracts\ResumeSubscriptionCommand;
use Core\Billing\Contracts\SubscriptionView;
use Core\Billing\Contracts\UpsertCustomer;
use Core\Billing\Contracts\UpsertCustomerCommand;
use Core\Billing\Domain\Exception\InvalidCustomerTransition;
use Core\Billing\Domain\Exception\InvalidSubscriptionTransition;
use Core\Billing\Domain\Port\SubscriptionPeriodRepository;
use Core\Support\Access\AccessScope;
use Core\Support\Clock;
use DateTimeImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use ReflectionObject;
use Tests\TestCase;

/**
 * ADR-0093 — the corrections the review of Lot 10 brought, pinned by
 * tests.
 *
 * Each of them was a real defect: a scheduler that stopped halfway, a
 * resume that the database refused, a payment declaration that gave a
 * service away, a plan change that could not happen, an erased customer
 * that came back to life, a retired version that could be published
 * again.
 */
final class BillingReviewFixesTest extends TestCase
{
    use RefreshDatabase;

    private const PROJECT = '22222222-2222-4222-8222-222222222222';

    /** The console account that records — and validates — the receipts. */
    private const OPERATOR = '00000000-0000-4000-8000-000000000000';

    private DateTimeImmutable $now;

    #[Test]
    public function the_scheduler_prepares_the_next_period_and_rolls_over(): void
    {
        $subscription = $this->activeSubscription('acme', 'mensuel');

        $periods = app(SubscriptionPeriodRepository::class);
        $current = $periods->findCurrent($subscription->id);
        self::assertNotNull($current);

        // Seven days before the deadline (the default lead time), the
        // next period is prepared (ADR-0072 §4).
        $this->windTo($current->endsAt->modify('-7 days'));

        $report = app(AdvanceSubscriptionsUseCase::class)->advance();
        self::assertSame(1, $report->renewalsPrepared);
        self::assertSame(0, $report->failed);

        $upcoming = $periods->findBySeq($subscription->id, $current->seq + 1);
        self::assertNotNull($upcoming);
        self::assertEquals($current->endsAt, $upcoming->startsAt);

        // At the deadline, the next period becomes the running one.
        $this->windTo($current->endsAt->modify('+1 second'));

        $report = app(AdvanceSubscriptionsUseCase::class)->advance();
        self::assertSame(1, $report->renewed + $report->pastDue + $report->expired);

        $running = $periods->findCurrent($subscription->id);
        self::assertNotNull($running);
        self::assertSame($upcoming->id, $running->id);
    }

    #[Test]
    public function a_contract_that_cannot_be_advanced_does_not_stop_the_pass(): void
    {
        $blocked = $this->activeSubscription('bloquee', 'mensuel');
        $healthy = $this->activeSubscription('saine', 'mensuel');

        $periods = app(SubscriptionPeriodRepository::class);
        $blockedCurrent = $periods->findCurrent($blocked->id);
        $healthyCurrent = $periods->findCurrent($healthy->id);
        self::assertNotNull($blockedCurrent);
        self::assertNotNull($healthyCurrent);

        // A legacy row that overlaps the slot the renewal would take:
        // the renewal of that contract cannot be written.
        DB::table('subscription_periods')->insert([
            'id' => (string) Str::uuid(),
            'subscription_id' => $blocked->id,
            'project_id' => self::PROJECT,
            'seq' => 99,
            'kind' => 'paid',
            'starts_at' => $blockedCurrent->endsAt,
            'ends_at' => $blockedCurrent->endsAt->modify('+1 day'),
            'state' => 'upcoming',
            'invoice_id' => null,
            'reason' => null,
            'paid_at' => null,
            'created_at' => $this->now,
        ]);

        $this->windTo($blockedCurrent->endsAt->modify('-7 days'));

        $report = app(AdvanceSubscriptionsUseCase::class)->advance();

        // The blocked contract is counted, the other one is advanced.
        self::assertSame(1, $report->failed);
        self::assertSame(1, $report->renewalsPrepared);

        $healthyUpcoming = $periods->findBySeq($healthy->id, $healthyCurrent->seq + 1);
        self::assertNotNull($healthyUpcoming);
    }

    #[Test]
    public function a_resume_after_a_prepared_renewal_succeeds(): void
    {
        $subscription = $this->activeSubscription('acme', 'mensuel');

        $periods = app(SubscriptionPeriodRepository::class);
        $current = $periods->findCurrent($subscription->id);
        self::assertNotNull($current);

        // The renewal is prepared, then the operator suspends the
        // contract and takes it back: the current period is prolonged,
        // and the next one moves with it (ADR-0072 §2).
        $this->windTo($current->endsAt->modify('-7 days'));
        app(AdvanceSubscriptionsUseCase::class)->advance();

        $this->windTo($current->endsAt->modify('-3 days'));
        app(PauseSubscription::class)->pause(new PauseSubscriptionCommand(
            projectId: self::PROJECT,
            subscriptionId: $subscription->id,
            reason: 'Pause de test',
            actor: 'test:billing',
            correlationId: null,
        ));

        $this->windTo($current->endsAt->modify('-1 day'));
        $resumed = app(ResumeSubscription::class)->resume(new ResumeSubscriptionCommand(
            projectId: self::PROJECT,
            subscriptionId: $subscription->id,
            actor: 'test:billing',
            correlationId: null,
        ));

        self::assertSame('active', $resumed->status);

        // The two periods no longer overlap, and the customer kept the
        // days of the pause.
        $renewed = $periods->findCurrent($subscription->id);
        self::assertNotNull($renewed);
        self::assertGreaterThan($current->endsAt, $renewed->endsAt);
    }

    #[Test]
    public function only_the_running_billed_period_can_be_declared_settled(): void
    {
        $subscription = $this->activeSubscription('acme', 'mensuel');

        $periods = app(SubscriptionPeriodRepository::class);
        $current = $periods->findCurrent($subscription->id);
        self::assertNotNull($current);

        // A second period is prepared, then the operator declares the
        // settlement of the **renewal** one: the contract must not wake
        // up on a period that does not run yet — and whose invoice is
        // not settled.
        $this->windTo($current->endsAt->modify('-7 days'));
        app(AdvanceSubscriptionsUseCase::class)->advance();

        $upcoming = $periods->findBySeq($subscription->id, $current->seq + 1);
        self::assertNotNull($upcoming);

        $this->expectException(InvalidSubscriptionTransition::class);

        app(ConfirmSubscriptionPeriodPayment::class)->confirm(new ConfirmSubscriptionPeriodPaymentCommand(
            projectId: self::PROJECT,
            subscriptionId: $subscription->id,
            seq: $upcoming->seq,
            reference: 'virement-2026-11-01',
            actor: 'test:billing',
            correlationId: null,
        ));
    }

    #[Test]
    public function an_immediate_plan_change_succeeds_after_a_prepared_renewal(): void
    {
        $subscription = $this->activeSubscription('acme', 'mensuel');
        $this->catalogue('annuel', 9000);

        $periods = app(SubscriptionPeriodRepository::class);
        $current = $periods->findCurrent($subscription->id);
        self::assertNotNull($current);

        // The renewal is prepared (the rank of the next period is
        // taken), then the operator changes the plan at once.
        $this->windTo($current->endsAt->modify('-7 days'));
        app(AdvanceSubscriptionsUseCase::class)->advance();

        $this->windTo($current->endsAt->modify('-3 days'));

        $changed = app(ChangeSubscriptionPlan::class)->changePlan(new ChangeSubscriptionPlanCommand(
            projectId: self::PROJECT,
            subscriptionId: $subscription->id,
            planCode: 'annuel',
            effective: 'immediate',
            actor: 'test:billing',
            correlationId: null,
        ));

        self::assertSame('active', $changed->status);

        $running = $periods->findCurrent($subscription->id);
        self::assertNotNull($running);
        self::assertSame($current->seq + 1, $running->seq);

        // ADR-0137 §5 — the new period is **billed**: it carries its own
        // invoice, and that invoice asks the new price.
        self::assertNotNull($running->invoiceId);

        $invoice = DB::table('invoices')->where('id', $running->invoiceId)->first();
        self::assertNotNull($invoice);
        self::assertSame('open', $invoice->status);
        self::assertIsNumeric($invoice->subtotal_minor);
        self::assertSame(9000, (int) $invoice->subtotal_minor);

        // The bill of the renewal that was prepared — the old price for
        // the same period — is annulled: the customer owes nothing for
        // a month he did not buy.
        $prepared = DB::table('invoices')
            ->where('subscription_id', $subscription->id)
            ->where('id', '!=', $running->invoiceId)
            ->where('status', 'void')
            ->count();

        self::assertSame(1, $prepared);
    }

    #[Test]
    public function an_immediate_plan_change_is_refused_when_the_renewal_is_already_paid(): void
    {
        $subscription = $this->activeSubscription('acme', 'mensuel');
        $this->catalogue('annuel', 9000);

        $periods = app(SubscriptionPeriodRepository::class);
        $current = $periods->findCurrent($subscription->id);
        self::assertNotNull($current);

        // The renewal is prepared…
        $this->windTo($current->endsAt->modify('-7 days'));
        app(AdvanceSubscriptionsUseCase::class)->advance();

        $upcoming = $periods->findBySeq($subscription->id, $current->seq + 1);
        self::assertNotNull($upcoming);
        self::assertNotNull($upcoming->invoiceId);

        // … and the customer pays it in advance.
        $this->settleInvoice($upcoming->invoiceId);

        $this->windTo($current->endsAt->modify('-3 days'));

        // ADR-0137 §5 — the money of that period is the customer's: the
        // change is refused rather than swallowed.
        $this->expectException(InvalidSubscriptionTransition::class);

        app(ChangeSubscriptionPlan::class)->changePlan(new ChangeSubscriptionPlanCommand(
            projectId: self::PROJECT,
            subscriptionId: $subscription->id,
            planCode: 'annuel',
            effective: 'immediate',
            actor: 'test:billing',
            correlationId: null,
        ));
    }

    #[Test]
    public function an_erased_customer_refuses_a_new_declaration(): void
    {
        $this->customer('acme');

        app(EraseCustomer::class)->erase(new EraseCustomerCommand(
            projectId: self::PROJECT,
            externalRef: 'acme',
            actor: 'test:billing',
            correlationId: null,
        ));

        $this->expectException(InvalidCustomerTransition::class);

        app(UpsertCustomer::class)->upsert(new UpsertCustomerCommand(
            projectId: self::PROJECT,
            externalRef: 'acme',
            displayName: 'ACME de nouveau',
            email: 'contact@acme.test',
            phone: null,
            locale: 'fr',
            metadata: [],
            expectedVersion: null,
            actor: 'test:billing',
            correlationId: null,
        ));
    }

    #[Test]
    public function a_retired_plan_version_cannot_be_published_again(): void
    {
        $this->catalogue('mensuel', 5000);

        $planId = DB::table('plans')->where('code', 'mensuel')->value('id');
        self::assertNotNull($planId);

        // The version is retired by the database itself, then the
        // trigger refuses to let it go back to `published`.
        DB::table('plan_versions')
            ->where('plan_id', $planId)
            ->update(['status' => 'retired']);

        $this->expectException(QueryException::class);

        DB::table('plan_versions')
            ->where('plan_id', $planId)
            ->update(['status' => 'published']);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->now = new DateTimeImmutable('2026-11-01T00:00:00Z');

        // ADR-0087 — the time is injected: the test drives the renewal
        // cycle without waiting for it.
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
     * The money arrives: an offline receipt settles the invoice, and the
     * receipt opens the period the invoice bought (ADR-0137 §1).
     */
    private function settleInvoice(string $invoiceId): void
    {
        $invoice = DB::table('invoices')->where('id', $invoiceId)->first();

        self::assertNotNull($invoice);

        $totalMinor = $invoice->total_minor;

        self::assertIsNumeric($totalMinor);

        $receipt = app(RecordManualReceipt::class)->record(new RecordManualReceiptCommand(
            projectId: self::PROJECT,
            invoiceId: $invoiceId,
            method: 'bank_transfer',
            reference: 'virement-test',
            amountMinor: (int) $totalMinor,
            currency: 'XAF',
            // ADR-0137 §1 — the day the customer handed the money over
            // is the day his service begins.
            receivedAt: $this->now->format('Y-m-d\TH:i:s\Z'),
            recordedBy: self::OPERATOR,
            actor: 'test:billing',
            correlationId: null,
        ));

        // The default threshold is zero (ADR-0094 §4): the receipt waits
        // for a validation, and **one** account is enough (ADR-0095).
        app(ApproveManualReceipt::class)->approve(new ApproveManualReceiptCommand(
            projectId: self::PROJECT,
            receiptId: $receipt->id,
            approver: self::OPERATOR,
            approved: true,
            actor: 'test:billing',
            correlationId: null,
        ));
    }

    /**
     * A customer, a plan, a published version and a **live** contract:
     * the first period is paid and settled, so the contract runs.
     */
    private function activeSubscription(string $customerRef, string $planCode): SubscriptionView
    {
        $this->customer($customerRef);
        $this->catalogue($planCode, 5000);

        $subscription = app(CreateSubscription::class)->create(new CreateSubscriptionCommand(
            projectId: self::PROJECT,
            customerRef: $customerRef,
            planCode: $planCode,
            trialDays: null,
            startAt: null,
            idempotencyKey: 'review-'.Str::uuid(),
            actor: 'test:billing',
            correlationId: null,
        ));

        // ADR-0137 §1 — the contract is born **without a period**: the
        // window it buys opens the day the money arrives.
        $invoice = DB::table('invoices')->where('subscription_id', $subscription->id)->first();
        self::assertNotNull($invoice);
        self::assertNull($invoice->period_id);
        self::assertIsString($invoice->id);

        // ADR-0094 §8 — the money arrives first: the invoice is settled
        // by an offline receipt.
        $this->settleInvoice($invoice->id);

        $periods = app(SubscriptionPeriodRepository::class);
        $current = $periods->findCurrent($subscription->id);
        self::assertNotNull($current);

        // ADR-0136 §4 — the receipt settles the period it opens and
        // releases the contract, exactly as the payment online does: the
        // first period needs no other declaration.
        self::assertNotNull(
            DB::table('subscription_periods')->where('id', $current->id)->value('paid_at'),
        );

        $view = app(GetSubscription::class)->get(
            new GetSubscriptionCommand(self::PROJECT, $subscription->id),
            AccessScope::forProject(self::PROJECT),
        );

        self::assertNotNull($view);
        self::assertSame('active', $view->status);

        return $view;
    }

    private function customer(string $externalRef): void
    {
        app(UpsertCustomer::class)->upsert(new UpsertCustomerCommand(
            projectId: self::PROJECT,
            externalRef: $externalRef,
            displayName: 'Client '.$externalRef,
            email: null,
            phone: null,
            locale: 'fr',
            metadata: [],
            expectedVersion: null,
            actor: 'test:billing',
            correlationId: null,
        ));
    }

    /**
     * A plan and a **published** version — the terms a contract freezes.
     *
     * The helper is idempotent: a plan that already exists keeps the
     * version it has published (a plan carries one published version at
     * a time — ADR-0071 §2).
     */
    private function catalogue(string $code, int $priceMinor): void
    {
        $existing = DB::table('plans')
            ->where('project_id', self::PROJECT)
            ->where('code', $code)
            ->exists();

        if ($existing) {
            return;
        }

        app(CreatePlan::class)->create(new CreatePlanCommand(
            projectId: self::PROJECT,
            code: $code,
            name: 'Plan '.$code,
            description: null,
            visibility: 'private',
            sortOrder: 0,
            actor: 'test:billing',
            correlationId: null,
        ));

        $version = app(CreatePlanVersion::class)->createVersion(new CreatePlanVersionCommand(
            projectId: self::PROJECT,
            planCode: $code,
            priceMinor: $priceMinor,
            currency: 'XAF',
            intervalUnit: 'month',
            intervalCount: 1,
            trialDays: 0,
            graceDays: 7,
            graceAccess: true,
            features: [],
            actor: 'test:billing',
            correlationId: null,
        ));

        app(PublishPlanVersion::class)->publish(new PublishPlanVersionCommand(
            projectId: self::PROJECT,
            planCode: $code,
            version: $version->version,
            actor: 'test:billing',
            correlationId: null,
        ));
    }

    private function windTo(DateTimeImmutable $moment): void
    {
        $clock = $this->app->make(Clock::class);
        $this->now = $moment;

        $property = (new ReflectionObject($clock))->getProperty('moment');
        $property->setValue($clock, $moment);
    }
}
