@extends('portal::layout')
@section('title', trim('Facture '.($detail->invoice->number ?? '')))
@section('content')
@php
    use Core\Portal\Application\Support\PortalFormat as F;
    $invoice = $detail->invoice;
    [$label, $tone] = F::invoiceStatus($invoice->status);
    // Une collecte est déjà lancée : le client doit confirmer celle-là,
    // pas en lancer une autre.
    $enCours = false;
    foreach ($detail->payments as $paiement) {
        if ($paiement->status === 'pending') { $enCours = true; break; }
    }
@endphp
<p class="crumb"><a href="/portal/invoices">← Factures</a></p>
<h1>{{ $invoice->number ?? 'Facture' }} <span class="badge badge--{{ $tone }}">{{ $label }}</span></h1>

{{-- ADR-0125 §1 — la facture imprimable du client : le même document que
     celui de l'API et de la console, avec l'en-tête du projet. --}}
<p><a class="button button--ghost" href="/portal/invoices/{{ $invoice->id }}/document">Télécharger la facture</a></p>

@if ($error)
    <div class="alert" id="pay-error" role="alert" tabindex="-1">{{ $error }}</div>
@endif

<section class="card card--flush">
    <table class="lines">
        <caption class="sr-only">Détail de la facture</caption>
        <thead><tr><th scope="col">Désignation</th><th scope="col" class="num">Qté</th><th scope="col" class="num">Montant</th></tr></thead>
        <tbody>
        @foreach ($invoice->lines as $line)
            <tr>
                <td>{{ $line->description }}@if($line->periodStart)<br><span class="muted small">{{ F::date($line->periodStart) }} → {{ F::date($line->periodEnd) }}</span>@endif</td>
                <td class="num">{{ $line->quantity }}</td>
                <td class="num">{{ F::money($line->amountMinor, $invoice->currency) }}</td>
            </tr>
        @endforeach
        </tbody>
        <tfoot>
            @if ($invoice->taxMinor > 0)
                <tr><th scope="row" colspan="2">Sous-total</th><td class="num">{{ F::money($invoice->subtotalMinor, $invoice->currency) }}</td></tr>
                <tr><th scope="row" colspan="2">Taxes</th><td class="num">{{ F::money($invoice->taxMinor, $invoice->currency) }}</td></tr>
            @endif
            <tr class="total"><th scope="row" colspan="2">Total</th><td class="num">{{ F::money($invoice->totalMinor, $invoice->currency) }}</td></tr>
        </tfoot>
    </table>
    <div class="pad">
        <dl class="facts">
            <div><dt>Émise le</dt><dd>{{ F::date($invoice->issuedAt) }}</dd></div>
            @if ($invoice->status === 'open' && $invoice->dueAt)<div><dt>Échéance</dt><dd>{{ F::date($invoice->dueAt) }}</dd></div>@endif
            @if ($invoice->paidAt)<div><dt>Payée le</dt><dd>{{ F::date($invoice->paidAt) }}</dd></div>@endif
        </dl>
        {{-- ADR-0137 §1 — la première facture d'un contrat : la période
             qu'elle achète n'existe pas encore, elle s'ouvre le jour de
             son paiement. --}}
        @if ($invoice->subscriptionId && ! $invoice->periodId)
            <p class="note">Votre abonnement commence le jour où cette facture est payée.</p>
        @endif
    </div>
</section>

@if ($enCours)
    <p class="note" id="pay-pending">Un paiement est déjà en cours sur cette facture. Confirmez-le sur votre téléphone ; s'il n'aboutit pas, revenez ici pour en lancer un autre.</p>
@elseif ($detail->payable)
    <section class="card card--alert" aria-labelledby="pay-title">
        <h2 id="pay-title" class="card__title">Payer cette facture</h2>
        <form method="post" action="/portal/invoices/{{ $invoice->id }}/pay" class="form">
            <input type="hidden" name="_csrf" value="{{ $csrf }}">
            <input type="hidden" name="nonce" value="{{ $detail->formNonce }}">

            <fieldset class="choices">
                <legend>Moyen de paiement</legend>
                @foreach ($detail->channels as $channel)
                    <label class="choice">
                        <input type="radio" name="channel" value="{{ $channel }}" @checked($loop->first) required>
                        <span>{{ F::channel($channel) }}</span>
                    </label>
                @endforeach
            </fieldset>

            <div class="field">
                <label class="field__label" for="phone">Numéro de téléphone du compte</label>
                <span id="phone-hint" class="muted small">Format : +237 6XX XX XX XX, avec l'indicatif du pays.</span>
                <input class="field__input" id="phone" type="tel" name="phone" inputmode="tel" autocomplete="tel" placeholder="+237 6XX XX XX XX" aria-describedby="{{ $error ? 'pay-error phone-hint' : 'phone-hint' }}" @if($error) aria-invalid="true" @endif required>
            </div>

            <button type="submit" class="button button--block">Payer {{ F::money($invoice->totalMinor - $invoice->amountPaidMinor, $invoice->currency) }}</button>
        </form>
    </section>
@elseif ($invoice->status === 'open' && ($principal->readOnly ?? false))
    <p class="note">Consultation seule : cette facture ne peut pas être payée depuis cette session.</p>
@elseif ($invoice->status === 'open')
    <p class="note">Le paiement en ligne n'est pas disponible pour cette facture. Contactez le support pour la régler.</p>
@endif

{{-- ADR-0134 §4 — la commande abandonnée : le client annule lui-même
     l'achat qu'il ne veut plus payer. La facture est annulée (jamais
     supprimée), le pack n'est pas rechargé. --}}
@if ($invoice->status === 'open' && $invoice->amountPaidMinor === 0 && ! ($principal->readOnly ?? false))
    <section class="card" aria-labelledby="abandon-title">
        <h2 id="abandon-title" class="card__title">Vous ne voulez plus de cette commande ?</h2>
        <p class="note">Elle est annulée : le rechargement n'a pas lieu et la facture ne reste plus à régler.</p>
        <form method="post" action="/portal/invoices/{{ $invoice->id }}/abandon" class="inline">
            <input type="hidden" name="_csrf" value="{{ $csrf }}">
            <button type="submit" class="button button--danger-ghost">Annuler cette commande</button>
        </form>
    </section>
@endif

@if (count($detail->payments) > 0)
    <section class="card card--flush">
        <h2 class="card__title pad">Paiements</h2>
        @foreach ($detail->payments as $payment)
            @php [$plabel, $ptone] = F::paymentStatus($payment->status); @endphp
            <div class="row">
                <div class="row__main">
                    <strong>{{ F::money($payment->amountMinor, $payment->currency) }}</strong>
                    <span class="muted small">{{ F::date($payment->settledAt ?? $payment->createdAt) }}</span>
                </div>
                <span class="badge badge--{{ $ptone }}">{{ $plabel }}</span>
            </div>
        @endforeach
    </section>
@endif
@endsection
