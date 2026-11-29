<?php

declare(strict_types=1);

namespace Core\Billing\Tests\Integration;

use Core\Billing\Contracts\ApproveManualReceipt;
use Core\Billing\Contracts\ApproveManualReceiptCommand;
use Core\Billing\Contracts\ConfirmSubscriptionPeriodPayment;
use Core\Billing\Contracts\ConfirmSubscriptionPeriodPaymentCommand;
use Core\Billing\Contracts\CreateInvoice;
use Core\Billing\Contracts\CreateInvoiceCommand;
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
use Core\Billing\Contracts\GrantComplimentaryPeriod;
use Core\Billing\Contracts\GrantComplimentaryPeriodCommand;
use Core\Billing\Contracts\InvoiceLineInput;
use Core\Billing\Contracts\IssueInvoice;
use Core\Billing\Contracts\IssueInvoiceCommand;
use Core\Billing\Contracts\ManageBillingSettings;
use Core\Billing\Contracts\PublishPlanVersion;
use Core\Billing\Contracts\PublishPlanVersionCommand;
use Core\Billing\Contracts\RecordManualReceipt;
use Core\Billing\Contracts\RecordManualReceiptCommand;
use Core\Billing\Contracts\SaveBillingSettingsCommand;
use Core\Billing\Contracts\SuspendCustomer;
use Core\Billing\Contracts\SuspendCustomerCommand;
use Core\Billing\Contracts\UpsertCustomer;
use Core\Billing\Contracts\UpsertCustomerCommand;
use Core\Billing\Domain\Exception\InvalidSubscriptionTransition;
use Core\Support\Access\AccessScope;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * ADR-0070 / ADR-0071 / ADR-0072 — the commerce of a project, against a
 * real PostgreSQL.
 *
 * The rules these tests pin are the ones the code could otherwise break
 * quietly:
 *
 *  - the customer's contact is **stored in clear** (ADR-0123) and the
 *    uniqueness of an address is **per project** (ADR-0070 §1, ADR-0083);
 *  - a published plan version is **frozen** — in the database, by the
 *    trigger (ADR-0071 §2);
 *  - the payment declaration of Lot 10 **moves no money** — it writes the
 *    fact, and the invoice arrives with Lot 11 (ADR-0092 §2).
 */
final class BillingFlowTest extends TestCase
{
    use RefreshDatabase;

    private const PROJECT = '11111111-1111-4111-8111-111111111111';

    #[Test]
    public function a_customer_is_declared_once_and_its_contact_is_stored_in_clear(): void
    {
        $customers = app(UpsertCustomer::class);

        $created = $customers->upsert(new UpsertCustomerCommand(
            projectId: self::PROJECT,
            externalRef: 'acme',
            displayName: 'ACME',
            email: 'Contact@Acme.test',
            phone: '+237690000000',
            locale: 'fr',
            metadata: ['segment' => 'b2b'],
            expectedVersion: null,
            actor: 'test:billing',
            correlationId: null,
        ));

        self::assertSame('acme', $created->externalRef);
        self::assertSame(1, $created->version);

        // ADR-0123 — the address reaches the disk as it is: normalised
        // (ADR-0070 §4), readable, and never a ciphertext.
        $row = DB::table('customers')->where('external_ref', 'acme')->first();

        self::assertNotNull($row);
        self::assertSame('contact@acme.test', $row->email);
        self::assertSame('+237690000000', $row->phone);

        // The upsert is idempotent by reference: the same call updates.
        $updated = $customers->upsert(new UpsertCustomerCommand(
            projectId: self::PROJECT,
            externalRef: 'acme',
            displayName: 'ACME SA',
            email: 'Contact@Acme.test',
            phone: '+237690000000',
            locale: 'fr',
            metadata: [],
            expectedVersion: null,
            actor: 'test:billing',
            correlationId: null,
        ));

        self::assertSame($created->id, $updated->id);
        self::assertSame('ACME SA', $updated->displayName);
        self::assertSame(2, $updated->version);
        self::assertSame(1, DB::table('customers')->count());
    }

    #[Test]
    public function an_address_is_free_in_another_project(): void
    {
        $customers = app(UpsertCustomer::class);

        $customers->upsert(new UpsertCustomerCommand(
            projectId: self::PROJECT,
            externalRef: 'acme',
            displayName: 'ACME',
            email: 'contact@acme.test',
            phone: null,
            locale: 'fr',
            metadata: [],
            expectedVersion: null,
            actor: 'test:billing',
            correlationId: null,
        ));

        // The uniqueness of an address is per project (ADR-0070 §Sécurité):
        // another project's customer may carry the same address.
        $other = $customers->upsert(new UpsertCustomerCommand(
            projectId: '22222222-2222-4222-8222-222222222222',
            externalRef: 'acme',
            displayName: 'ACME (autre projet)',
            email: 'contact@acme.test',
            phone: null,
            locale: 'fr',
            metadata: [],
            expectedVersion: null,
            actor: 'test:billing',
            correlationId: null,
        ));

        self::assertSame('acme', $other->externalRef);
        self::assertSame(2, DB::table('customers')->count());
    }

    #[Test]
    public function erasing_a_customer_destroys_its_identity_and_keeps_its_row(): void
    {
        $customers = app(UpsertCustomer::class);

        $created = $customers->upsert(new UpsertCustomerCommand(
            projectId: self::PROJECT,
            externalRef: 'acme',
            displayName: 'ACME',
            email: 'contact@acme.test',
            phone: '+237690000000',
            locale: 'fr',
            metadata: ['segment' => 'b2b'],
            expectedVersion: null,
            actor: 'test:billing',
            correlationId: null,
        ));

        $erased = app(EraseCustomer::class)->erase(new EraseCustomerCommand(
            projectId: self::PROJECT,
            externalRef: 'acme',
            actor: 'test:billing',
            correlationId: null,
        ));

        self::assertSame('erased', $erased->status);
        self::assertNull($erased->email);
        self::assertNull($erased->phone);
        self::assertSame('', $erased->displayName);

        // The row stays: the invoices reference it (ADR-0083).
        $row = DB::table('customers')->where('id', $created->id)->first();

        self::assertNotNull($row);
        self::assertNull($row->email);
        self::assertNull($row->phone);
        self::assertNotNull($row->erased_at);
    }

    #[Test]
    public function the_erasure_empties_the_draft_invoices_when_the_project_renounces_to_keep_the_identity(): void
    {
        [$customerId, $draftId, $issuedId] = $this->customerWithInvoices();

        $this->keepInvoiceIdentity(false);

        app(EraseCustomer::class)->erase(new EraseCustomerCommand(
            projectId: self::PROJECT,
            externalRef: 'acme',
            actor: 'test:billing',
            correlationId: null,
        ));

        // ADR-0094 §7 — the draft invoice follows the choice of the
        // project: its frozen identity is emptied at the erasure.
        $draft = DB::table('invoices')->where('id', $draftId)->first();

        self::assertNotNull($draft);
        self::assertSame('{}', $draft->customer_snapshot);

        // An issued invoice is a document: its snapshot is frozen by the
        // database, and the receivable subsists (ADR-0094 §7, ADR-0083 §4).
        $issued = DB::table('invoices')->where('id', $issuedId)->first();

        self::assertNotNull($issued);
        $issuedSnapshot = $issued->customer_snapshot;
        self::assertIsString($issuedSnapshot);
        self::assertStringContainsString('ACME', $issuedSnapshot);
        self::assertNotSame('{}', $issuedSnapshot);
        self::assertNotNull(DB::table('customers')->where('id', $customerId)->value('erased_at'));
    }

    #[Test]
    public function the_draft_invoices_keep_their_identity_when_the_project_keeps_it(): void
    {
        [, $draftId] = $this->customerWithInvoices();

        $this->keepInvoiceIdentity(true);

        app(EraseCustomer::class)->erase(new EraseCustomerCommand(
            projectId: self::PROJECT,
            externalRef: 'acme',
            actor: 'test:billing',
            correlationId: null,
        ));

        // ADR-0094 §7 — the default is to keep it: the draft invoice
        // keeps the name it was drawn with.
        $draft = DB::table('invoices')->where('id', $draftId)->first();

        self::assertNotNull($draft);
        $draftSnapshot = $draft->customer_snapshot;
        self::assertIsString($draftSnapshot);
        self::assertStringContainsString('ACME', $draftSnapshot);
    }

    #[Test]
    public function a_suspended_customer_loses_its_rights(): void
    {
        $customers = app(UpsertCustomer::class);

        $customers->upsert(new UpsertCustomerCommand(
            projectId: self::PROJECT,
            externalRef: 'acme',
            displayName: 'ACME',
            email: null,
            phone: null,
            locale: 'fr',
            metadata: [],
            expectedVersion: null,
            actor: 'test:billing',
            correlationId: null,
        ));

        $suspended = app(SuspendCustomer::class)->suspend(new SuspendCustomerCommand(
            projectId: self::PROJECT,
            externalRef: 'acme',
            actor: 'test:billing',
            correlationId: null,
        ));

        self::assertSame('suspended', $suspended->status);
    }

    #[Test]
    public function a_published_plan_version_is_frozen_by_the_database(): void
    {
        $this->publishPlan('pro', 5_000);

        // ADR-0071 §2 — a published version's terms are frozen, in the
        // database: the trigger refuses the change.
        $this->expectException(QueryException::class);

        DB::table('plan_versions')
            ->where('plan_id', DB::table('plans')->where('code', 'pro')->value('id'))
            ->update(['price_minor' => 9_999]);
    }

    #[Test]
    public function a_trial_subscription_becomes_active_through_a_complimentary_period(): void
    {
        $this->publishPlan('pro', 5_000);
        $this->declareCustomer('acme');

        $subscription = app(CreateSubscription::class)->create(new CreateSubscriptionCommand(
            projectId: self::PROJECT,
            customerRef: 'acme',
            planCode: 'pro',
            trialDays: 14,
            startAt: null,
            idempotencyKey: 'key-1',
            actor: 'test:billing',
            correlationId: null,
        ));

        self::assertSame('trialing', $subscription->status);
        self::assertNotNull($subscription->trialEndsAt);
        self::assertTrue($subscription->hasAccess);

        // The trial period exists, and it is free.
        $periods = DB::table('subscription_periods')->where('subscription_id', $subscription->id)->get();

        self::assertCount(1, $periods);
        $firstPeriod = $periods->first();
        self::assertNotNull($firstPeriod);
        self::assertSame('trial', $firstPeriod->kind);

        // ADR-0092 §1 — the complimentary period is the public path to
        // `active` in this lot: no invoice, no money.
        $active = app(GrantComplimentaryPeriod::class)->grant(new GrantComplimentaryPeriodCommand(
            projectId: self::PROJECT,
            subscriptionId: $subscription->id,
            days: 30,
            reason: 'Offre de lancement',
            actor: 'test:billing',
            correlationId: null,
        ));

        self::assertSame('active', $active->status);
    }

    #[Test]
    public function the_payment_declaration_writes_the_fact_and_moves_no_money(): void
    {
        $this->publishPlan('pro', 5_000);
        $this->declareCustomer('acme');

        $subscription = app(CreateSubscription::class)->create(new CreateSubscriptionCommand(
            projectId: self::PROJECT,
            customerRef: 'acme',
            planCode: 'pro',
            trialDays: null,
            startAt: null,
            idempotencyKey: 'key-2',
            actor: 'test:billing',
            correlationId: null,
        ));

        self::assertSame('incomplete', $subscription->status);

        // ADR-0137 §2 — the first invoice is issued **without a period**:
        // the window it buys opens the day the money arrives.
        $invoice = DB::table('invoices')->where('subscription_id', $subscription->id)->first();

        self::assertNotNull($invoice);
        self::assertSame('open', $invoice->status);
        self::assertNull($invoice->period_id);
        self::assertSame(0, DB::table('subscription_periods')->where('subscription_id', $subscription->id)->count());

        // ADR-0094 §8 — the declaration refuses a period whose invoice
        // is not settled: it no longer creates the fact, it constates
        // the one the encaissement wrote. Here there is not even a
        // period yet — the money has to arrive first.
        $this->expectException(InvalidSubscriptionTransition::class);

        app(ConfirmSubscriptionPeriodPayment::class)->confirm(new ConfirmSubscriptionPeriodPaymentCommand(
            projectId: self::PROJECT,
            subscriptionId: $subscription->id,
            seq: 1,
            reference: 'virement-2026-10-27',
            actor: 'test:billing',
            correlationId: null,
        ));
    }

    #[Test]
    public function the_receipt_constates_the_money_that_arrived_and_moves_none(): void
    {
        $this->publishPlan('pro', 5_000);
        $this->declareCustomer('acme');

        $subscription = app(CreateSubscription::class)->create(new CreateSubscriptionCommand(
            projectId: self::PROJECT,
            customerRef: 'acme',
            planCode: 'pro',
            trialDays: null,
            startAt: null,
            idempotencyKey: 'key-3',
            actor: 'test:billing',
            correlationId: null,
        ));

        $invoice = DB::table('invoices')->where('subscription_id', $subscription->id)->first();

        self::assertNotNull($invoice);
        self::assertSame('open', $invoice->status);

        // ADR-0137 §2 — the invoice carries no period: the period opens
        // the day the money arrives.
        self::assertNull($invoice->period_id);

        $invoiceId = $invoice->id;
        self::assertIsString($invoiceId);

        // The money arrives: an offline receipt settles the invoice. The
        // default threshold is zero (ADR-0094 §4), so the receipt waits
        // for a validation — and **one** account is enough (ADR-0095).
        $receipt = app(RecordManualReceipt::class)->record(new RecordManualReceiptCommand(
            projectId: self::PROJECT,
            invoiceId: $invoiceId,
            method: 'bank_transfer',
            reference: 'virement-2026-10-27',
            amountMinor: 5_000,
            currency: 'XAF',
            receivedAt: '2026-10-27T08:00:00Z',
            recordedBy: '00000000-0000-4000-8000-000000000000',
            actor: 'test:billing',
            correlationId: null,
        ));

        app(ApproveManualReceipt::class)->approve(new ApproveManualReceiptCommand(
            projectId: self::PROJECT,
            receiptId: $receipt->id,
            approver: '00000000-0000-4000-8000-000000000000',
            approved: true,
            actor: 'test:billing',
            correlationId: null,
        ));

        // ADR-0137 §1 — the money arrived: the first period opens the
        // day it arrived, and the contract is released.
        $period = DB::table('subscription_periods')->where('subscription_id', $subscription->id)->first();

        self::assertNotNull($period);
        self::assertIsInt($period->seq);
        self::assertSame('paid', $period->kind);
        self::assertSame('current', $period->state);
        self::assertSame($invoiceId, $period->invoice_id);
        self::assertNotNull($period->paid_at);

        $entriesBefore = DB::table('ledger_entries')->count();

        // ADR-0136 §4 — the validated receipt settles the period the
        // invoice carries and releases the contract: the declaration is
        // no longer needed, and the ledger is untouched by it (the
        // receipt already wrote it — ADR-0092 §2).
        $view = app(GetSubscription::class)->get(
            new GetSubscriptionCommand(self::PROJECT, $subscription->id),
            AccessScope::forProject(self::PROJECT),
        );

        self::assertNotNull($view);
        self::assertSame('active', $view->status);

        $settled = DB::table('subscription_periods')->where('id', $period->id)->first();

        self::assertNotNull($settled);
        self::assertNotNull($settled->paid_at);

        // A second declaration is refused — and moves no money.
        try {
            app(ConfirmSubscriptionPeriodPayment::class)->confirm(new ConfirmSubscriptionPeriodPaymentCommand(
                projectId: self::PROJECT,
                subscriptionId: $subscription->id,
                seq: $period->seq,
                reference: 'virement-2026-10-27',
                actor: 'test:billing',
                correlationId: null,
            ));

            self::fail('A settled period cannot be declared settled twice.');
        } catch (InvalidSubscriptionTransition) {
            // Expected — and nothing was written.
        }

        self::assertSame($entriesBefore, DB::table('ledger_entries')->count());
    }

    #[Test]
    public function the_contract_of_another_project_is_not_found(): void
    {
        $this->publishPlan('pro', 5_000);
        $this->declareCustomer('acme');

        $subscription = app(CreateSubscription::class)->create(new CreateSubscriptionCommand(
            projectId: self::PROJECT,
            customerRef: 'acme',
            planCode: 'pro',
            trialDays: 7,
            startAt: null,
            idempotencyKey: 'key-3',
            actor: 'test:billing',
            correlationId: null,
        ));

        // ADR-0069 §2 / S-04 — a contract of another project is not
        // found, never "forbidden".
        $found = app(GetSubscription::class)->get(
            new GetSubscriptionCommand('99999999-9999-4999-8999-999999999999', $subscription->id),
            AccessScope::forProject('99999999-9999-4999-8999-999999999999'),
        );

        self::assertNull($found);
    }

    /**
     * A customer, a draft invoice and an issued invoice.
     *
     * @return array{string, string, string} the customer id, the draft invoice id, the issued invoice id
     */
    private function customerWithInvoices(): array
    {
        $created = app(UpsertCustomer::class)->upsert(new UpsertCustomerCommand(
            projectId: self::PROJECT,
            externalRef: 'acme',
            displayName: 'ACME',
            email: 'contact@acme.test',
            phone: '+237690000000',
            locale: 'fr',
            metadata: [],
            expectedVersion: null,
            actor: 'test:billing',
            correlationId: null,
        ));

        $draft = app(CreateInvoice::class)->create(new CreateInvoiceCommand(
            projectId: self::PROJECT,
            customerRef: 'acme',
            lines: [new InvoiceLineInput('Scolarité — mars', 1, 25_000)],
            actor: 'test:billing',
        ));

        $issued = app(CreateInvoice::class)->create(new CreateInvoiceCommand(
            projectId: self::PROJECT,
            customerRef: 'acme',
            lines: [new InvoiceLineInput('Scolarité — avril', 1, 50_000)],
            actor: 'test:billing',
        ));

        app(IssueInvoice::class)->issue(new IssueInvoiceCommand(
            projectId: self::PROJECT,
            invoiceId: $issued->id,
            actor: 'test:billing',
        ));

        return [$created->id, $draft->id, $issued->id];
    }

    /**
     * ADR-0129 §2 — the choice of the project, written through the same
     * door as the console.
     */
    private function keepInvoiceIdentity(bool $keep): void
    {
        app(ManageBillingSettings::class)->save(new SaveBillingSettingsCommand(
            projectId: self::PROJECT,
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
            actor: 'test:billing',
            retainInvoiceIdentity: $keep,
        ), AccessScope::forProject(self::PROJECT));
    }

    private function declareCustomer(string $externalRef): void
    {
        app(UpsertCustomer::class)->upsert(new UpsertCustomerCommand(
            projectId: self::PROJECT,
            externalRef: $externalRef,
            displayName: 'Client',
            email: null,
            phone: null,
            locale: 'fr',
            metadata: [],
            expectedVersion: null,
            actor: 'test:billing',
            correlationId: null,
        ));
    }

    private function publishPlan(string $code, int $priceMinor): void
    {
        app(CreatePlan::class)->create(new CreatePlanCommand(
            projectId: self::PROJECT,
            code: $code,
            name: 'Plan '.$code,
            description: null,
            visibility: 'public',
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
            features: ['api_access' => ['type' => 'boolean', 'enabled' => true]],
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
}
