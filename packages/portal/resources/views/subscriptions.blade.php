@extends('portal::layout')
@section('title', 'Abonnement')
@section('content')
@php
    use Core\Portal\Application\Support\PortalFormat as F;
    // A read session shows the contract and refuses every gesture: the
    // buttons that would be refused are not drawn.
    $readOnly = ($principal->readOnly ?? false);
@endphp
<header class="page-head">
    <div>
        <h1>Mon abonnement</h1>
        <p>Ce que vous payez, ce qui se termine et ce que vous pouvez changer.</p>
    </div>
</header>

@forelse ($subscriptions as $sub)
    @php
        [$label, $tone] = F::subscriptionState($sub->status, $sub->currentPeriodId ?? null);
        // ADR-0137 §2 — the bill of this contract, when it has one: a
        // contract signed outside the portal (console, API, session
        // serveur à serveur) comes with its invoice already issued.
        $facture = $factures[$sub->id] ?? null;
    @endphp
    <section class="card" aria-labelledby="sub-{{ $loop->index }}-title">
        <div class="card__head">
            <h2 id="sub-{{ $loop->index }}-title" class="card__title">{{ ucfirst($sub->planCode) }}</h2>
            <span class="badge badge--{{ $tone }}">{{ $label }}</span>
        </div>
        <dl class="facts">
            <div><dt>Tarif</dt><dd>{{ F::money($sub->priceMinor, $sub->currency) }} {{ F::interval($sub->intervalUnit, $sub->intervalCount) }}</dd></div>
            @if ($sub->currentPeriodStart)
                <div><dt>Période en cours</dt><dd>{{ F::date($sub->currentPeriodStart) }} → {{ F::date($sub->currentPeriodEnd) }}</dd></div>
            @endif
            @if ($sub->trialEndsAt)
                <div><dt>Fin de l'essai</dt><dd>{{ F::date($sub->trialEndsAt) }}</dd></div>
            @endif
            <div><dt>Abonné depuis</dt><dd>{{ F::date($sub->createdAt) }}</dd></div>
        </dl>

        @if ($sub->status === 'incomplete' && ($sub->currentPeriodId ?? null) === null)
            @if ($facture)
                <p class="note">Votre facture {{ $facture->number ?? '' }} est prête. Votre abonnement commence le jour où vous la payez — pas avant.</p>
            @else
                <p class="note">Votre commande est enregistrée, mais aucune facture n'a encore été émise : rien ne vous est demandé tant que vous ne la demandez pas. Votre abonnement commence le jour où vous payez.</p>
            @endif
        @endif

        @if ($sub->pendingPlanVersionId)
            <p class="note">Un changement d'offre est programmé pour la fin de la période en cours.</p>
        @endif

        @if ($sub->cancelAtPeriodEnd)
            <p class="note">Ce contrat ne sera pas renouvelé : il se termine le {{ F::date($sub->currentPeriodEnd) }}. Vous gardez l'accès jusque-là.</p>
        @endif
    </section>

    {{-- ADR-0134 §1 — le changement d'offre est **visible** sur la page de
         l'abonnement : c'est là que le client se demande « comment
         changer de plan ? ». Le geste n'est proposé que s'il aboutit :
         contrat vivant, pas déjà en fin de période, pas de changement
         déjà programmé. --}}
    <section class="card card--flush" aria-labelledby="actions-{{ $loop->index }}-title">
        <div class="card__head">
            <h2 id="actions-{{ $loop->index }}-title" class="card__title">Que voulez-vous faire ?</h2>
        </div>

        {{-- ADR-0136 §2, §3, ADR-0137 §4 — a command that has no
             invoice yet: the customer asks for his bill when he wants
             it, and he can abandon the order as long as nothing has
             been billed. The bill says what it buys, and the
             subscription opens the day it is **paid**. --}}
        @if ($sub->status === 'incomplete' && ($sub->currentPeriodId ?? null) === null)
            <div class="row">
                <div class="row__main">
                    <strong>Payer mon abonnement</strong>
                    @if ($facture)
                        <span class="muted small">Votre facture est prête : votre abonnement commence le jour où vous la payez — pas avant.</span>
                    @else
                        <span class="muted small">La facture est émise à votre demande, et votre abonnement commence le jour où vous la payez — pas avant.</span>
                    @endif
                </div>
                @if ($facture)
                    <a class="button button--sm" href="/portal/invoices/{{ $facture->id }}">Voir la facture</a>
                @else
                    @unless ($readOnly)
                        <form method="post" action="/portal/subscriptions/{{ $sub->id }}/invoice" class="inline">
                            <input type="hidden" name="_csrf" value="{{ $csrf }}">
                            <button type="submit" class="button button--sm">Recevoir la facture</button>
                        </form>
                    @endunless
                @endif
            </div>

            @unless ($readOnly || $facture)
                <div class="row">
                    <div class="row__main">
                        <strong>Annuler ma commande</strong>
                        <span class="muted small">Aucune facture n'a été émise : vous pouvez choisir une autre offre.</span>
                    </div>
                    <form method="post" action="/portal/subscriptions/{{ $sub->id }}/abandon" class="inline">
                        <input type="hidden" name="_csrf" value="{{ $csrf }}">
                        <button type="submit" class="button button--sm button--danger-ghost">Annuler la commande</button>
                    </form>
                </div>
            @endunless
        @endif

        @if (! $readOnly && ($principal->branding->allowPlanChange ?? false)
            && in_array($sub->status, ['active', 'trialing', 'past_due'], true)
            && ! $sub->cancelAtPeriodEnd && ! $sub->pendingPlanVersionId)
            <div class="row">
                <div class="row__main">
                    <strong>Changer d'offre</strong>
                    <span class="muted small">Le tarif choisi s'applique à la fin de la période en cours — ou dès maintenant, si vous le demandez sur la page des offres ; vous gardez le vôtre jusque-là.</span>
                </div>
                <a class="button button--sm button--ghost" href="/portal/plans">Voir les offres</a>
            </div>
        @endif

        @if ($sub->cancelAtPeriodEnd)
            @if ($principal->branding->allowSelfCancel && ! $readOnly)
                <div class="row">
                    <div class="row__main">
                        <strong>Reprendre le renouvellement</strong>
                        <span class="muted small">Votre contrat repart pour une nouvelle période, facturée comme les précédentes.</span>
                    </div>
                    <form method="post" action="/portal/subscriptions/{{ $sub->id }}/keep" class="inline">
                        <input type="hidden" name="_csrf" value="{{ $csrf }}">
                        <button type="submit" class="button button--sm">Reprendre</button>
                    </form>
                </div>
            @endif
        @elseif (! $readOnly && $principal->branding->allowPlanChange && in_array($sub->status, ['canceled', 'expired'], true))
            <div class="row">
                <div class="row__main">
                    <strong>Renouveler mon abonnement</strong>
                    <span class="muted small">Un nouveau contrat sur la même offre ; sa facture vous attend ensuite.</span>
                </div>
                <form method="post" action="/portal/subscriptions/{{ $sub->id }}/renew" class="inline">
                    <input type="hidden" name="_csrf" value="{{ $csrf }}">
                    <input type="hidden" name="nonce" value="{{ $nonce }}">
                    <button type="submit" class="button button--sm">Renouveler</button>
                </form>
            </div>
        @elseif (! $readOnly && $principal->branding->allowSelfCancel && in_array($sub->status, ['active', 'trialing', 'past_due'], true))
            <div class="row">
                <div class="row__main">
                    <strong>Ne pas renouveler</strong>
                    <span class="muted small">Vous gardez l'accès jusqu'à la fin de la période payée.</span>
                </div>
                <form method="post" action="/portal/subscriptions/{{ $sub->id }}/cancel" class="inline">
                    <input type="hidden" name="_csrf" value="{{ $csrf }}">
                    <button type="submit" class="button button--sm button--danger-ghost">Ne pas renouveler</button>
                </form>
            </div>
        @endif
    </section>
@empty
    <section class="card"><p class="empty">Vous n'avez aucun abonnement.</p></section>
@endforelse

@if ($principal->branding->supportUrl)
    <p class="note">Une question sur votre facture ? <a href="{{ $principal->branding->supportUrl }}" rel="noopener noreferrer">Contactez le support</a>.</p>
@endif

<p><a class="button button--ghost" href="/portal/plans">Voir les offres et tarifs</a></p>
@endsection
