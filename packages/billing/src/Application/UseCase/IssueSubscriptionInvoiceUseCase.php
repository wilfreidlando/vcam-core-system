<?php

declare(strict_types=1);

namespace Core\Billing\Application\UseCase;

use Core\Billing\Application\Service\PeriodInvoiceIssuer;
use Core\Billing\Application\Support\InvoiceViews;
use Core\Billing\Contracts\InvoiceView;
use Core\Billing\Contracts\IssueSubscriptionInvoice;
use Core\Billing\Contracts\IssueSubscriptionInvoiceCommand;
use Core\Billing\Domain\Exception\InvalidSubscriptionTransition;
use Core\Billing\Domain\Exception\SubscriptionNotFound;
use Core\Billing\Domain\Model\Customer;
use Core\Billing\Domain\Model\SubscriptionStatus;
use Core\Billing\Domain\Port\BillingSettingsRepository;
use Core\Billing\Domain\Port\CustomerRepository;
use Core\Billing\Domain\Port\InvoiceLineRepository;
use Core\Billing\Domain\Port\InvoiceRepository;
use Core\Billing\Domain\Port\SubscriptionRepository;
use Core\Support\Clock;
use Core\Support\UnitOfWork;
use DateInterval;

/**
 * ADR-0137 §2 — the first invoice of a contract, at the customer's
 * request.
 *
 * A contract signed from the portal is born `incomplete`, **without a
 * period, without an invoice, without a number and without a receivable**
 * (ADR-0136 §1) : a customer who has only clicked has not asked to be
 * billed. This use case is the gesture that says "I want my bill".
 *
 * It issues **the invoice alone**. The period does not exist yet:
 *
 * - it opens **the day the money arrives** (ADR-0137 §1) — the customer
 *   pays a month that begins with his payment, never a month that began
 *   before he had paid anything;
 * - the invoice therefore names the **duration** it buys (« 1 mois »), not
 *   a window it cannot keep;
 * - it falls due when the order does (ADR-0137 §3) : the order is
 *   abandoned when it is not paid, and the two clocks are one.
 *
 * The **anchor** of the contract is not moved here: it is the day the
 * money arrives that anchors the contract and the periods that follow
 * (ADR-0071 §4).
 *
 * It is refused when the contract is not waiting for its first invoice —
 * it already has a period (the invoice is out), it is not `incomplete`
 * (a trial needs no bill), or it is dead.
 */
final readonly class IssueSubscriptionInvoiceUseCase implements IssueSubscriptionInvoice
{
    public function __construct(
        private UnitOfWork $unitOfWork,
        private SubscriptionRepository $subscriptions,
        private BillingSettingsRepository $settings,
        private CustomerRepository $customers,
        private InvoiceRepository $invoices,
        private InvoiceLineRepository $lines,
        private PeriodInvoiceIssuer $invoiceIssuer,
        private Clock $clock,
    ) {}

    public function issue(IssueSubscriptionInvoiceCommand $command): InvoiceView
    {
        return $this->unitOfWork->transactional(function () use ($command): InvoiceView {
            $now = $this->clock->now();

            $subscription = $this->subscriptions->findById($command->subscriptionId);

            if ($subscription === null || $subscription->projectId !== $command->projectId) {
                throw SubscriptionNotFound::becauseId($command->subscriptionId);
            }

            if ($subscription->status !== SubscriptionStatus::Incomplete) {
                throw new InvalidSubscriptionTransition(
                    "The contract {$subscription->id} is not waiting for a first invoice (ADR-0136 §2).",
                );
            }

            if ($subscription->currentPeriodId !== null) {
                throw new InvalidSubscriptionTransition(
                    "The contract {$subscription->id} already has its period: its invoice is out (ADR-0136 §2).",
                );
            }

            // ADR-0137 §2 — the contract waits for **one** first invoice.
            // It has no period until the money arrives, so the invoice
            // itself is what says the bill is already out.
            if ($this->invoices->findOpenBySubscriptionId($subscription->id) !== null) {
                throw new InvalidSubscriptionTransition(
                    "The contract {$subscription->id} already has its invoice (ADR-0137 §2).",
                );
            }

            $settings = $this->settings->find($command->projectId);

            // ADR-0137 §3 — the invoice falls due when the order does.
            $dueAt = $now->add(new DateInterval('PT'.$settings->incompleteExpiryHours.'H'));

            $invoiceId = $this->invoiceIssuer->issueFirst($subscription, $dueAt);

            $invoice = $this->invoices->findById($invoiceId);

            if ($invoice === null) {
                throw SubscriptionNotFound::becauseId($subscription->id);
            }

            $customer = $this->customers->findById($invoice->customerId);
            $customerRef = $customer instanceof Customer ? $customer->externalRef : '';

            return InvoiceViews::from(
                $invoice,
                $customerRef,
                $this->lines->listByInvoice($invoice->id),
            );
        });
    }
}
