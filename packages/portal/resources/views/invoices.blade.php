@extends('portal::layout')
@section('title', 'Factures')
@section('content')
@php use Core\Portal\Application\Support\PortalFormat as F; @endphp
<header class="page-head">
    <div>
        <h1>Factures</h1>
        <p>{{ count($invoices) }} {{ count($invoices) > 1 ? 'factures' : 'facture' }} dans votre historique</p>
    </div>
</header>

<section class="card card--flush" aria-labelledby="invoices-title">
    <div class="card__head">
        <h2 id="invoices-title" class="card__title">Liste des factures</h2>
    </div>
    @if (count($invoices) > 0)
        <table class="lines">
            <caption class="sr-only">Liste des factures</caption>
            <thead>
                <tr>
                    <th scope="col">Facture</th>
                    <th scope="col">Émise le</th>
                    <th scope="col">Échéance</th>
                    <th scope="col" class="num">Montant</th>
                    <th scope="col">Statut</th>
                    <th scope="col"><span class="sr-only">Action</span></th>
                </tr>
            </thead>
            <tbody>
            @foreach ($invoices as $invoice)
                @php [$label, $tone] = F::invoiceStatus($invoice->status); @endphp
                <tr>
                    <td class="ref"><a href="/portal/invoices/{{ $invoice->id }}">{{ $invoice->number ?? 'Facture' }}</a></td>
                    <td class="muted">{{ F::date($invoice->issuedAt) }}</td>
                    <td class="muted">@if($invoice->status === 'open' && $invoice->dueAt){{ F::date($invoice->dueAt) }}@else—@endif</td>
                    <td class="num money">{{ F::money($invoice->totalMinor, $invoice->currency) }}</td>
                    <td><span class="badge badge--{{ $tone }}">{{ $label }}</span></td>
                    <td class="num">
                        @if ($invoice->status === 'open' && ! ($principal->readOnly ?? false))
                            <a class="button button--sm" href="/portal/invoices/{{ $invoice->id }}">Payer</a>
                        @else
                            <a class="button button--sm button--ghost" href="/portal/invoices/{{ $invoice->id }}">Voir</a>
                        @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @else
        <p class="empty">Aucune facture pour le moment.</p>
    @endif
</section>

<p class="note">Une facture annulée reste dans votre historique : elle garde son numéro et n'est jamais supprimée.</p>
@endsection
