<?php

declare(strict_types=1);

namespace Core\Billing\Contracts;

/**
 * ADR-0119 §2 — un pack du catalogue d'un projet, tel qu'il est lu.
 *
 * Le pack est une **offre** : ce que le projet propose à ses clients.
 * Le `code` est la clé sous laquelle le projet range son offre ; le
 * client final ne le voit jamais.
 *
 * ADR-0135 §2 — le pack porte un **prix fixe** (`priceMinor`), et c'est
 * ce que l'opérateur saisit. Le prix unitaire (`unitPriceMinor`) n'est
 * qu'une conséquence : il est déduit, et sert à la console qui montre
 * « 1 000 XAF le pack, soit 1 XAF l'unité ».
 *
 * L'argent est en unités mineures (G5).
 */
final readonly class SupplementPackView
{
    public function __construct(
        public string $code,
        public string $meter,
        public int $quantity,
        /** Le prix total du pack — ADR-0135 §2. */
        public int $priceMinor,
        /** Le prix d'une unité, déduit du prix du pack. */
        public int $unitPriceMinor,
        /** Le prix du pack — le même montant que `priceMinor`, sous le nom que les lecteurs attendaient. */
        public int $totalMinor,
        public string $label,
    ) {}
}
