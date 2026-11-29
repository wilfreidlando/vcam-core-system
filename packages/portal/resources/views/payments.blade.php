@extends('portal::layout')
@section('title', 'Paiements')
@section('content')
@php use Core\Portal\Application\Support\PortalFormat as F; @endphp
<header class="page-head">
    <div>
        <h1>Paiements</h1>
        <p>Chaque ligne correspond à une tentative de paiement. Ouvrez la facture pour voir son détail et son reçu.</p>
    </div>
</header>

<section class="card card--flush" aria-labelledby="payments-title">
    <div class="card__head">
        <h2 id="payments-title" class="card__title">Vos paiements</h2>
    </div>
    @if (count($lines) > 0)
        <table class="lines">
            <caption class="sr-only">Vos paiements</caption>
            <thead>
                <tr>
                    <th scope="col">Facture</th>
                    <th scope="col">Date</th>
                    <th scope="col" class="num">Montant</th>
                    <th scope="col">Statut</th>
                </tr>
            </thead>
            <tbody>
            @foreach ($lines as $line)
                @php [$label, $tone] = F::paymentStatus($line->payment->status); @endphp
                <tr>
                    <td class="ref"><a href="/portal/invoices/{{ $line->invoiceId }}">{{ $line->invoiceNumber ?? 'Facture' }}</a></td>
                    <td class="muted">{{ F::date($line->payment->settledAt ?? $line->payment->createdAt) }}</td>
                    <td class="num money">{{ F::money($line->payment->amountMinor, $line->payment->currency) }}</td>
                    <td>
                        <span class="badge badge--{{ $tone }}">{{ $label }}</span>
                        @if ($line->payment->status === 'failed' && $line->payment->failureReason)
                            <span class="small failure">{{ $line->payment->failureReason }}</span>
                        @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @else
        <p class="empty">Aucun paiement pour le moment.</p>
    @endif
</section>
@endsection
