<?php

declare(strict_types=1);

namespace Core\Billing\Application\Service;

use Core\Billing\Contracts\ConfirmSubscriptionPeriodPayment;
use Core\Billing\Contracts\ConfirmSubscriptionPeriodPaymentCommand;
use Core\Billing\Domain\Model\Invoice;
use Core\Billing\Domain\Model\PeriodKind;
use Core\Billing\Domain\Model\PeriodState;
use Core\Billing\Domain\Model\SubscriptionPeriod;
use Core\Billing\Domain\Model\SubscriptionStatus;
use Core\Billing\Domain\Port\BillingSettingsRepository;
use Core\Billing\Domain\Port\InvoiceRepository;
use Core\Billing\Domain\Port\SubscriptionPeriodRepository;
use Core\Billing\Domain\Port\SubscriptionRepository;
use Core\Support\Clock;
use Core\Support\Identifier;
use DateTimeImmutable;

/**
 * ADR-0073 §4, ADR-0094 §8, ADR-0137 §1 — the invoice of a contract that
 * has just been settled opens its period.
 *
 * The period is constated paid and the subscription leaves `incomplete`,
 * `trialing` or `past_due` for `active`, with its
 * `subscription.activated` event, in the very transaction that credited
 * the invoice.
 *
 * **The three paths of the settlement share this code** (ADR-0136 §4) :
 * the payment online, the receipt recorded below the threshold, and the
 * receipt validated above it. A customer who paid in cash at the agency
 * must have the same rights as one who paid on the portal — a path that
 * left the contract locked would keep a paying customer without service.
 *
 * **ADR-0137 §1 — a contract that has no period yet opens it now.** The
 * first invoice of a contract is issued before any period exists: the
 * window it buys is not known, because it opens the day the money
 * arrives. This service is where that moment happens:
 *
 * - the period is created (`seq 1`, `kind = paid`, `state = current`),
 *   starting **the instant the money arrived** ;
 * - the anchor of the contract is posed on that instant — the day the
 *   contract really starts, and the day the periods that follow are
 *   computed from ;
 * - the invoice is linked to the period it just opened.
 *
 * The instant of the money is the one each path knows: the allocation of
 * a payment, the `received_at` of a receipt handed over at the agency —
 * not the day the operator validated it.
 *
 * An invoice that is not the one of the running period (a late payment of
 * an old period) books its money and releases nothing: the contract
 * refuses the declaration, and that refusal is not an error.
 */
final readonly class SubscriptionPeriodSettler
{
    public function __construct(
        private SubscriptionPeriodRepository $periods,
        private SubscriptionRepository $subscriptions,
        private InvoiceRepository $invoices,
        private BillingSettingsRepository $settings,
        private ConfirmSubscriptionPeriodPayment $confirmPeriod,
        private Identifier $identifier,
        private Clock $clock,
    ) {}

    /**
     * The invoice has just been settled: the period it carries is settled
     * too, and the contract it holds is released.
     *
     * @param DateTimeImmutable|null $receivedAt the instant the money arrived — the
     *                                           day the customer handed it over, when the path knows it
     */
    public function settleThePeriodOf(Invoice $invoice, ?DateTimeImmutable $receivedAt = null): void
    {
        if ($invoice->status->value !== 'paid') {
            return;
        }

        // ADR-0137 §2 — the first invoice of a contract carries no
        // period: the period opens now.
        if ($invoice->periodId === null) {
            $this->openTheFirstPeriodOf($invoice, $receivedAt);

            return;
        }

        $period = $this->periods->findById($invoice->periodId);

        if ($period === null || $period->isPaid()) {
            return;
        }

        $now = $this->clock->now();

        switch ($period->state) {
            // The period the contract is running: the payment releases it
            // (`incomplete`/`trialing`/`past_due` → `active`). Any refusal here is a
            // real error and rolls the whole transaction back — nothing is swallowed.
            case PeriodState::Current:
                $this->confirmPeriod->confirm(new ConfirmSubscriptionPeriodPaymentCommand(
                    projectId: $invoice->projectId,
                    subscriptionId: $period->subscriptionId,
                    seq: $period->seq,
                    reference: $invoice->number,
                    actor: 'service:invoice-payment',
                    correlationId: null,
                ));

                return;

                // The renewal invoice is issued ahead of the period (ADR-0072 §4) and the
                // customer may pay it ahead: the period is constated paid now, so that at
                // the turn of the period the contract is NOT sent to `past_due`.
            case PeriodState::Upcoming:
                $period->markPaid($now);

                if ($invoice->number !== null && $period->reason === null) {
                    $period->reason = $invoice->number;
                }

                $this->periods->save($period);

                return;

                // A late payment of a period that is over: the money is booked, nothing to release.
            case PeriodState::Closed:
                return;
        }
    }

    /**
     * ADR-0137 §1 — the contract that was waiting for its first invoice
     * starts **now**: the period opens the day the money arrived, and the
     * anchor of the contract is posed on that day.
     *
     * The invoice that is settled is the one of a contract that has no
     * period yet; anything else — a free invoice, a trial, a dead
     * contract — is none of this service's business.
     */
    private function openTheFirstPeriodOf(Invoice $invoice, ?DateTimeImmutable $receivedAt): void
    {
        if ($invoice->subscriptionId === null) {
            return;
        }

        $subscription = $this->subscriptions->findById($invoice->subscriptionId);

        if ($subscription === null || $subscription->projectId !== $invoice->projectId) {
            return;
        }

        // The contract already runs: its period is not this one.
        if ($subscription->currentPeriodId !== null) {
            return;
        }

        // Only a contract waiting for its first invoice opens here: a
        // trial has its period since the signature, and a dead contract
        // is not released.
        if ($subscription->status !== SubscriptionStatus::Incomplete) {
            return;
        }

        $now = $this->clock->now();

        // The money arrived: the payment was allocated, or the customer
        // handed the cash over at the agency.
        $start = $receivedAt ?? $invoice->paidAt ?? $now;

        $settings = $this->settings->find($subscription->projectId);

        $period = new SubscriptionPeriod(
            id: $this->identifier->generate(),
            subscriptionId: $subscription->id,
            projectId: $subscription->projectId,
            seq: 1,
            kind: PeriodKind::Paid,
            startsAt: $start,
            endsAt: $subscription->interval->endOf($start, $settings->zone()),
            state: PeriodState::Current,
            invoiceId: $invoice->id,
            reason: null,
            paidAt: null,
            createdAt: $now,
        );

        $this->periods->save($period);

        // ADR-0071 §4, ADR-0137 §1 — the anchor moves once, and only
        // while the contract has no period: it is the day the contract
        // really starts, and the periods that follow are aligned on it.
        $subscription->anchorTo($start);
        $subscription->attachPeriod($period->id, $now);

        $this->subscriptions->save($subscription);

        // The invoice names the period it just opened. The document
        // itself does not move (ADR-0073 §1) — only this link, which
        // the database trigger does not watch.
        $invoice->attachPeriod($period->id);
        $invoice->version++;

        $this->invoices->save($invoice);

        // The declaration settles the period and releases the contract
        // (`incomplete` → `active`) — the same code as for any other
        // settlement (ADR-0092 §2).
        $this->confirmPeriod->confirm(new ConfirmSubscriptionPeriodPaymentCommand(
            projectId: $invoice->projectId,
            subscriptionId: $subscription->id,
            seq: $period->seq,
            reference: $invoice->number,
            actor: 'service:invoice-payment',
            correlationId: null,
        ));
    }
}
