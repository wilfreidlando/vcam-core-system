<?php

declare(strict_types=1);

namespace Core\Billing\Contracts;

/**
 * ADR-0136 §2 — the invoice of the first period of a contract, asked
 * for by the customer.
 *
 * The command names the contract whose first invoice is wanted: nothing
 * else. The period is created with the invoice, at the date of the
 * issuance (ADR-0136 §2) — the customer does not choose a date, he asks
 * for a bill.
 */
final readonly class IssueSubscriptionInvoiceCommand
{
    /**
     * @param string $actor "portal:<uuid>", "operator:<uuid>" or "service:<name>" — who asked for the write
     */
    public function __construct(
        public string $projectId,
        public string $subscriptionId,
        public string $actor = '',
        public ?string $correlationId = null,
    ) {}
}
