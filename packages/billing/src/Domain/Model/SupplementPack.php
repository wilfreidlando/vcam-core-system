<?php

declare(strict_types=1);

namespace Core\Billing\Domain\Model;

use Core\Billing\Domain\Exception\InvalidBillingSettings;

/**
 * ADR-0119 §2 — un pack : une quantité achetée, proposée au client.
 *
 * Le pack est une **déclaration du projet** (ADR-0119 §1) : il vit dans
 * les réglages du projet, au même titre que les correspondances
 * capacité → compteur (ADR-0074 §5).
 *
 * Il porte cinq choses — le compteur étendu, la quantité, le **prix du
 * pack**, et le libellé lu par le client — plus le `code` sous lequel le
 * projet range son offre. Le client final ne voit jamais le code.
 *
 * ADR-0135 §2 — le pack porte un **prix fixe**, pas un prix unitaire.
 * L'opérateur saisit « 1000 messages = 1000 XAF » ; il ne saisit plus
 * « 1000 messages à 1000 XAF l'unité », qui se multipliait en
 * 1 000 000 XAF sur la facture du client. Le prix unitaire n'est plus
 * qu'une **conséquence** : il se déduit du prix du pack, et il n'existe
 * que parce que le supplément fige ses conditions (ADR-0117 §4).
 *
 * Les règles vivent ici, dans le code : le schéma ne porte pas de règle
 * métier (ADR-0074 §1).
 */
final readonly class SupplementPack
{
    /** Au plus 20 packs par projet (ADR-0119 §2). */
    public const MAXIMUM_PER_PROJECT = 20;

    /**
     * Les bornes du catalogue — le prix du pack doit rester dans l'entier
     * 64 bits, et un pack au-delà de ces bornes n'est de toute façon pas
     * un pack.
     */
    public const MAXIMUM_QUANTITY = 1_000_000;

    public const MAXIMUM_PRICE_MINOR = 100_000_000;

    private function __construct(
        /** L'identifiant stable du pack dans son projet (« pack-50 »). */
        public string $code,
        /** Le compteur du projet que le pack étend (ADR-0074 §3). */
        public string $meter,
        /** Le nombre d'unités ajoutées à la limite. */
        public int $quantity,
        /** Le prix **total** du pack, en unités mineures (G5). */
        public int $priceMinor,
        /** Le libellé lu par le client (« Pack de 50 messages »). */
        public string $label,
    ) {}

    /**
     * Un pack déclaré, vérifié.
     *
     * Le refus est une **validation applicative** : la ligne de réglages
     * est refusée entière, jamais corrigée en silence (ADR-0119 §2).
     *
     * @throws InvalidBillingSettings quand le pack n'est pas une offre valide
     */
    public static function validated(
        string $code,
        string $meter,
        int $quantity,
        int $priceMinor,
        string $label,
    ): self {
        if (preg_match('/^[a-z0-9_-]{1,64}$/', $code) !== 1) {
            throw InvalidBillingSettings::because('Un pack porte un code en minuscules, chiffres, « _ » et « - » (64 caractères au plus).');
        }

        if (preg_match('/^[a-z0-9_.]{1,64}$/', $meter) !== 1) {
            throw InvalidBillingSettings::because('Un pack porte un compteur en minuscules, chiffres, « _ » et « . » (64 caractères au plus).');
        }

        if ($quantity < 1) {
            throw InvalidBillingSettings::because('Un pack porte au moins une unité.');
        }

        if ($quantity > self::MAXIMUM_QUANTITY) {
            throw InvalidBillingSettings::because('Un pack porte au plus '.self::MAXIMUM_QUANTITY.' unités.');
        }

        if ($priceMinor < 0) {
            throw InvalidBillingSettings::because('Le prix d\'un pack ne peut pas être négatif.');
        }

        // ADR-0121 — un pack à prix nul ne peut pas être vendu : le grand
        // livre refuse une ligne à zéro (ADR-0073 §1), et l'achat d'un
        // supplément à prix nul est refusé avant toute écriture
        // (ADR-0117 §4). Un pack offert serait donc une offre que le
        // portail proposerait et que personne ne pourrait acheter.
        if ($priceMinor === 0) {
            throw InvalidBillingSettings::because(
                'Un pack porte un prix strictement positif : le Core ne peut pas facturer un montant nul.'
            );
        }

        if ($priceMinor > self::MAXIMUM_PRICE_MINOR) {
            throw InvalidBillingSettings::because('Le prix d\'un pack est plafonné : au-delà, la multiplication déborderait.');
        }

        // ADR-0135 §2 — le prix du pack est **exactement** le prix de ce
        // que le client achète. Le supplément fige ses conditions sous la
        // forme « quantité × prix unitaire » (ADR-0117 §4) : si le prix
        // du pack ne se divise pas par la quantité, le prix unitaire
        // serait une fraction, et une facture ne porte pas de fraction
        // (G5). Le pack est donc refusé, avec le chiffre qui manque.
        if ($priceMinor % $quantity !== 0) {
            throw InvalidBillingSettings::because(sprintf(
                'Le prix du pack (%s) doit être divisible par la quantité (%s) : sinon le prix d\'une unité ne serait pas un nombre entier.',
                number_format($priceMinor, 0, ',', ' '),
                number_format($quantity, 0, ',', ' '),
            ));
        }

        $label = trim($label);

        if ($label === '') {
            throw InvalidBillingSettings::because('Un pack porte un libellé : c\'est ce que le client lit.');
        }

        if (mb_strlen($label) > 120) {
            throw InvalidBillingSettings::because('Le libellé d\'un pack ne dépasse pas 120 caractères.');
        }

        return new self($code, $meter, $quantity, $priceMinor, $label);
    }

    /**
     * Le pack lu dans la colonne des réglages.
     *
     * Une ligne illisible est **ignorée** plutôt que fatale : un réglage
     * corrompu ne doit pas rendre le portail illisible.
     *
     * Une ligne écrite avant l'ADR-0135 portait un prix **unitaire** :
     * elle est lue par le prix du pack qu'elle décrivait — la même
     * offre, la même facture. La prochaine sauvegarde du catalogue la
     * réécrit au format nouveau.
     *
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): ?self
    {
        $code = $data['code'] ?? null;
        $meter = $data['meter'] ?? null;
        $quantity = $data['quantity'] ?? null;
        $label = $data['label'] ?? null;

        if (! is_string($code) || ! is_string($meter) || ! is_string($label)) {
            return null;
        }

        if (! is_int($quantity)) {
            return null;
        }

        $price = $data['price_minor'] ?? null;

        if (! is_int($price)) {
            $unitPrice = $data['unit_price_minor'] ?? null;

            if (! is_int($unitPrice)) {
                return null;
            }

            $price = $unitPrice * $quantity;
        }

        try {
            return self::validated($code, $meter, $quantity, $price, $label);
        } catch (InvalidBillingSettings) {
            return null;
        }
    }

    /**
     * Le pack tel qu'il est rangé dans les réglages.
     *
     * @return array{code: string, meter: string, quantity: int, price_minor: int, label: string}
     */
    public function toArray(): array
    {
        return [
            'code' => $this->code,
            'meter' => $this->meter,
            'quantity' => $this->quantity,
            'price_minor' => $this->priceMinor,
            'label' => $this->label,
        ];
    }

    /**
     * Ce que coûte le pack, en unités mineures (G5) — ADR-0135 §2 : c'est
     * son prix, tel que l'opérateur l'a saisi.
     */
    public function totalMinor(): int
    {
        return $this->priceMinor;
    }

    /**
     * Le prix d'une unité — une **conséquence** du prix du pack, jamais
     * une saisie. Le supplément fige ses conditions sous cette forme
     * (ADR-0117 §4).
     */
    public function unitPriceMinor(): int
    {
        return intdiv($this->priceMinor, $this->quantity);
    }
}
