<?php

declare(strict_types=1);

namespace Core\Billing\Contracts;

use RuntimeException;

/**
 * ADR-0136 §2 — the first invoice of a contract, at the customer's
 * request.
 *
 * A contract signed from the portal is born `incomplete`, **without a
 * period, without an invoice, without a number and without a receivable**
 * (ADR-0136 §1) : the customer who only clicked has not asked to be
 * billed yet. This contract is the gesture that says "I want my bill":
 * the first period is created **and** the invoice issued in one
 * transaction, and the period starts **the day the invoice is issued**
 * (ADR-0136 §2).
 */
interface IssueSubscriptionInvoice
{
    /**
     * @throws RuntimeException if the write is refused — an unknown
     *                          contract, one that already has its period,
     *                          or one that is not waiting for its first
     *                          invoice. The concrete exception type
     *                          lives in the Domain layer; Contracts must
     *                          not reference it (G3c).
     */
    public function issue(IssueSubscriptionInvoiceCommand $command): InvoiceView;
}
