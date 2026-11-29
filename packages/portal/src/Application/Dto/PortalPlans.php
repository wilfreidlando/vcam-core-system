<?php

declare(strict_types=1);

namespace Core\Portal\Application\Dto;

/**
 * The page of offers: what the project sells, and whether this customer
 * may move to it alone.
 */
final readonly class PortalPlans
{
    /**
     * @param list<PortalPlanOption> $options public plans, cheapest first
     * @param string|null $changeableSubscriptionId the contract a change would apply to, when the project allows it
     * @param string|null $immediateSubscriptionId the contract the change may be applied to **now**
     *                                             (ADR-0137 §5) — a contract that runs a billed period
     */
    public function __construct(
        public array $options,
        public ?string $changeableSubscriptionId,
        public bool $canSubscribe = false,
        public string $formNonce = '',
        public ?string $immediateSubscriptionId = null,
    ) {}

    public function canChange(): bool
    {
        return $this->changeableSubscriptionId !== null;
    }

    /**
     * ADR-0137 §5 — the customer may change **now**, not only at the end
     * of the period he paid.
     */
    public function canChangeNow(): bool
    {
        return $this->immediateSubscriptionId !== null;
    }
}
