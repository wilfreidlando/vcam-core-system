@extends('portal::layout')
@section('title', 'Accueil')
@section('content')
@php use Core\Portal\Application\Support\PortalFormat as F; @endphp

<header class="page-head">
    <div>
        <h1 class="hello">Bonjour {{ $home->customerName }}</h1>
        <p>{{ $principal->customerRef }} · votre espace client</p>
    </div>
</header>

@if ($home->dueByCurrency !== [])
    {{-- ADR-0134 — ce qui est dû se dit d'abord, avant les chiffres. --}}
    <section class="banner">
        <span class="banner__icon" aria-hidden="true">!</span>
        <div class="banner__main">
            <b>{{ count($home->openInvoices) > 1 ? 'Des factures attendent votre paiement' : 'Une facture attend votre paiement' }}</b>
            <span>Ouvrez la facture pour la régler : le paiement se fait depuis votre espace client.</span>
        </div>
        <div class="banner__amount">
            @foreach ($home->dueByCurrency as $currency => $minor)
                <b>{{ F::money($minor, $currency) }}</b>
            @endforeach
            <span>@if($home->nextDueAt)échéance le {{ F::date($home->nextDueAt) }}@else{{ 'en attente de règlement' }}@endif</span>
        </div>
        <a class="button banner__action" href="/portal/invoices">Voir les factures</a>
    </section>
@endif

{{-- Le bandeau de chiffres : chaque indicateur porte SA propre liste de
     définitions — une <dl> ne peut contenir que des <dt> et des <dd>
     (axe-core, règle `definition-list`). --}}
<div class="kpis" role="group" aria-label="Résumé">
    <div class="kpi {{ $home->dueByCurrency !== [] ? 'kpi--alert' : 'kpi--ok' }}">
        <dl class="kpi__pair">
            <dt class="kpi__label">{{ $home->dueByCurrency !== [] ? 'À régler' : 'Solde' }}</dt>
            @if ($home->dueByCurrency !== [])
                @foreach ($home->dueByCurrency as $currency => $minor)
                    <dd class="kpi__value">{{ F::money($minor, $currency) }}</dd>
                @endforeach
            @else
                <dd class="kpi__value">À jour</dd>
            @endif
        </dl>
        <p class="kpi__hint">@if($home->dueByCurrency === [])Aucune facture en attente@elseif($home->nextDueAt)Échéance le {{ F::date($home->nextDueAt) }}@else{{ count($home->openInvoices) }} {{ count($home->openInvoices) > 1 ? 'factures' : 'facture' }} en attente @endif</p>
    </div>

    <div class="kpi">
        <dl class="kpi__pair">
            <dt class="kpi__label">Prochain renouvellement</dt>
            <dd class="kpi__value">{{ $home->nextRenewalAt ? F::date($home->nextRenewalAt) : '—' }}</dd>
        </dl>
        <p class="kpi__hint">@if($home->nextRenewalAt){{ F::daysUntil($home->nextRenewalAt) }}@else Aucun contrat en cours @endif</p>
    </div>

    <div class="kpi">
        <dl class="kpi__pair">
            <dt class="kpi__label">Payé sur 12 mois</dt>
            @forelse ($home->paidLast12Months as $currency => $minor)
                <dd class="kpi__value">{{ F::money($minor, $currency) }}</dd>
            @empty
                <dd class="kpi__value">—</dd>
            @endforelse
        </dl>
        <p class="kpi__hint">Total de vos règlements</p>
    </div>
</div>

@if ($home->dueByCurrency !== [])
    <section class="card card--flush" aria-labelledby="due-title">
        <div class="card__head">
            <h2 id="due-title" class="card__title">Factures à régler</h2>
        </div>
        @foreach ($home->openInvoices as $invoice)
            <a class="row row--link" href="/portal/invoices/{{ $invoice->id }}">
                <div class="row__main">
                    <strong class="ref">{{ $invoice->number ?? 'Facture' }}</strong>
                    @if ($invoice->dueAt)<span class="muted small">Échéance {{ F::date($invoice->dueAt) }}</span>@endif
                </div>
                <div class="row__side">
                    <span class="amount amount--sm">{{ F::money($invoice->totalMinor - $invoice->amountPaidMinor, $invoice->currency) }}</span>
                    @unless (($principal->readOnly ?? false))
                        <span class="button button--sm" aria-hidden="true">Payer</span>
                    @endunless
                </div>
            </a>
        @endforeach
    </section>
@endif

<section class="card" aria-labelledby="subs-title">
    <div class="card__head">
        <h2 id="subs-title" class="card__title">Votre abonnement</h2>
        <a class="card__more" href="/portal/subscriptions">Gérer<span class="sr-only"> mon abonnement</span></a>
    </div>
    @forelse ($home->subscriptions as $sub)
        @php [$label, $tone] = F::subscriptionState($sub->status, $sub->currentPeriodId ?? null); @endphp
        <div class="row">
            <div class="row__main">
                <strong>{{ ucfirst($sub->planCode) }}</strong>
                <span class="muted small">{{ F::money($sub->priceMinor, $sub->currency) }} {{ F::interval($sub->intervalUnit, $sub->intervalCount) }}</span>
            </div>
            <span class="badge badge--{{ $tone }}">{{ $label }}</span>
        </div>
        @if ($sub->currentPeriodEnd)
            <p class="muted small">{{ $sub->cancelAtPeriodEnd ? 'Se termine le' : 'Prochaine échéance :' }} {{ F::date($sub->currentPeriodEnd) }}</p>
        @elseif ($sub->status === 'incomplete' && ($sub->currentPeriodId ?? null) === null)
            {{-- ADR-0136 §1 — the order waits for the customer's own
                 request: no invoice, no amount due. --}}
            <p class="muted small">Commande enregistrée — demandez votre facture quand vous le souhaitez.</p>
        @endif
    @empty
        <p class="empty">Aucun abonnement pour le moment.</p>
    @endforelse
</section>

@if ($home->entitlements && $home->entitlements->active)
    <section class="card" aria-labelledby="use-title">
        <div class="card__head">
            <h2 id="use-title" class="card__title">Utilisation</h2>
            <a class="card__more" href="/portal/usage">Tout voir<span class="sr-only"> l'utilisation</span></a>
        </div>
        @php $shown = 0; @endphp
        @foreach ($home->entitlements->entitlements as $e)
            @if ($e->type === 'limit' && $shown < 3)
                @php $shown++; @endphp
                @include('portal::partials.meter', ['e' => $e])
            @endif
        @endforeach
        @if ($shown === 0)
            <p class="empty">Aucun quota à suivre sur votre offre.</p>
        @endif
    </section>
@endif

@if (count($home->recentInvoices) > 0)
    <section class="card card--flush" aria-labelledby="activity-title">
        <div class="card__head">
            <h2 id="activity-title" class="card__title">Activité récente</h2>
            <a class="card__more" href="/portal/invoices">Toutes les factures</a>
        </div>
        <table class="lines">
            <caption class="sr-only">Activité récente</caption>
            <thead>
                <tr>
                    <th scope="col">Facture</th>
                    <th scope="col">Date</th>
                    <th scope="col" class="num">Montant</th>
                    <th scope="col">Statut</th>
                </tr>
            </thead>
            <tbody>
            @foreach ($home->recentInvoices as $invoice)
                @php [$ilabel, $itone] = F::invoiceStatus($invoice->status); @endphp
                <tr>
                    <td class="ref"><a href="/portal/invoices/{{ $invoice->id }}">{{ $invoice->number ?? 'Facture' }}</a></td>
                    <td class="muted">{{ F::date($invoice->issuedAt) }}</td>
                    <td class="num money">{{ F::money($invoice->totalMinor, $invoice->currency) }}</td>
                    <td><span class="badge badge--{{ $itone }}">{{ $ilabel }}</span></td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </section>
@endif
@endsection
