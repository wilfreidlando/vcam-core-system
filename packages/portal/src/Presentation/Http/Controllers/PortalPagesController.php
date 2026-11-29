<?php

declare(strict_types=1);

namespace Core\Portal\Presentation\Http\Controllers;

use Core\Portal\Application\Dto\PortalPrincipal;
use Core\Portal\Application\Exception\PortalActionRefused;
use Core\Portal\Application\Support\PortalPalette;
use Core\Portal\Application\UseCase\PortalSessionService;
use Core\Portal\Application\UseCase\PortalWorkspace;
use Core\Portal\Presentation\Http\Middleware\AuthenticatePortal;
use Core\Portal\Presentation\Http\PortalCookie;
use Core\Portal\Presentation\Http\PortalTheme;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * The pages of the portal (ADR-0075 §3). Thin: the rules are in
 * `PortalWorkspace`; this class only turns a request into a page.
 *
 * A route that is not in this class does not exist.
 */
final class PortalPagesController
{
    public function __construct(
        private readonly PortalSessionService $sessions,
        private readonly PortalWorkspace $workspace,
    ) {}

    public function enter(Request $request, string $token): Response|RedirectResponse
    {
        $exchanged = $this->sessions->exchange($token);

        if ($exchanged === null) {
            return response()->view('portal::link-invalid', [], 410);
        }

        $response = new RedirectResponse($exchanged->landingPath);
        $response->headers->setCookie(PortalCookie::make($request, $exchanged->cookieValue, $exchanged->cookieLifetimeSeconds));

        return $response;
    }

    public function theme(Request $request): Response
    {
        $cookie = $request->cookies->get(PortalCookie::name($request));
        $principal = $this->sessions->authenticate(is_string($cookie) ? $cookie : null);

        // Before any session (the login page) the brand is the project's public
        // one, named in the query; it is only a colour, validated like the rest.
        //
        // Audit #11 (garde-fou G-9): the stylesheet is public — the browser of
        // the customer fetches it before any session exists, so it cannot ask
        // for a session. It must therefore answer the same thing to everything
        // an anonymous caller may send: an unknown project, a project that
        // never chose a portal look, a malformed value. Only a project that
        // really has portal settings answers its own colour; the others get
        // the neutral palette, byte for byte, or the endpoint would be an
        // oracle telling those apart.
        $project = $request->query('project');
        $color = $principal?->branding->primaryColor
            ?? (is_string($project) && Str::isUuid($project) ? $this->sessions->publicPrimaryColor($project) : null);

        // Strictly validated, derived tokens included (WCAG 1.4.3): see PortalPalette.
        return response(PortalPalette::css($color), 200, [
            'Content-Type' => 'text/css; charset=utf-8',
        ]);
    }

    /**
     * ADR-0134 §3 — the theme the customer chose: light, dark, or
     * automatic (the operating system's choice).
     *
     * The choice travels in a cookie; the stylesheet reads it from the
     * `data-theme` attribute of `<html>`. No script is involved.
     */
    public function setTheme(Request $request): RedirectResponse|Response
    {
        $cookie = $request->cookies->get(PortalCookie::name($request));
        $principal = $this->sessions->authenticate(is_string($cookie) ? $cookie : null);

        // The route is outside the authenticated group (the login page
        // offers the choice too), so the anti-forgery token is checked
        // here: a customer with a live session must carry it. A visitor
        // without one changes a colour, and nothing else.
        if ($principal !== null && ! $this->sessions->isValidCsrf($principal, $request->string('_csrf')->toString())) {
            return response()->view('portal::error', [
                'principal' => $principal,
                'csrf' => $this->sessions->csrfToken($principal),
                'title' => 'Formulaire expiré',
                'message' => 'Votre formulaire n\'est plus valide. Retournez en arrière, rechargez la page et recommencez.',
            ], 419);
        }

        $theme = $request->string('theme')->toString();
        $response = new RedirectResponse($this->safeReturn($request));

        if ($theme === PortalTheme::LIGHT || $theme === PortalTheme::DARK) {
            $response->headers->setCookie(PortalTheme::make($request, $theme));
        } else {
            $response->headers->setCookie(PortalTheme::forget($request));
        }

        return $response;
    }

    public function home(Request $request): View
    {
        $who = $this->who($request);

        return $this->page('portal::home', $who, ['home' => $this->workspace->home($who)]);
    }

    public function subscriptions(Request $request): View
    {
        $who = $this->who($request);

        return $this->page('portal::subscriptions', $who, [
            'subscriptions' => $this->workspace->subscriptions($who),
            // ADR-0137 §2 — a contract signed outside the portal already
            // has its invoice: the page shows that bill instead of
            // offering a gesture that could only be refused.
            'factures' => $this->workspace->invoicesBySubscription($who),
            'nonce' => bin2hex(random_bytes(16)),
        ]);
    }

    public function invoices(Request $request): View
    {
        $who = $this->who($request);

        return $this->page('portal::invoices', $who, ['invoices' => $this->workspace->invoices($who)]);
    }

    public function invoice(Request $request, string $invoiceId): View|Response
    {
        $who = $this->who($request);
        $detail = Str::isUuid($invoiceId) ? $this->workspace->invoice($who, $invoiceId) : null;

        if ($detail === null) {
            return $this->notFound($who);
        }

        return $this->page('portal::invoice', $who, ['detail' => $detail, 'error' => null]);
    }

    public function pay(Request $request, string $invoiceId): View|Response
    {
        $who = $this->who($request);

        try {
            $outcome = $this->workspace->pay(
                $who,
                $invoiceId,
                $request->string('channel')->toString(),
                $request->string('phone')->toString(),
                $request->string('nonce')->toString(),
            );
        } catch (PortalActionRefused $refused) {
            $detail = Str::isUuid($invoiceId) ? $this->workspace->invoice($who, $invoiceId) : null;

            if ($detail === null) {
                return $this->notFound($who);
            }

            return response()->view('portal::invoice', $this->data($who, [
                'detail' => $detail,
                'error' => $refused->getMessage(),
                'themeReturn' => request()->getRequestUri(),
            ]), 422);
        }

        // Rendered, not redirected: the provider's address must not be
        // stored, and a redirect to another origin would be refused by the
        // `form-action 'self'` policy.
        return $this->page('portal::payment-started', $who, ['outcome' => $outcome]);
    }

    public function plans(Request $request): View
    {
        $who = $this->who($request);

        return $this->page('portal::plans', $who, ['plans' => $this->workspace->plansPage($who)]);
    }

    public function payments(Request $request): View
    {
        $who = $this->who($request);

        return $this->page('portal::payments', $who, ['lines' => $this->workspace->payments($who)]);
    }

    public function profile(Request $request): View|Response
    {
        $who = $this->who($request);
        $profile = $this->workspace->profile($who);

        return $profile === null ? $this->notFound($who) : $this->page('portal::profile', $who, ['profile' => $profile]);
    }

    public function changePlan(Request $request, string $subscriptionId): RedirectResponse|Response
    {
        $who = $this->who($request);

        // ADR-0137 §5 — the customer chooses the moment of the change:
        // at the end of the period he paid, or now.
        $immediate = $request->string('when')->toString() === 'immediate';

        try {
            $this->workspace->changePlan($who, $subscriptionId, $request->string('plan')->toString(), $immediate);
        } catch (PortalActionRefused $refused) {
            return response()->view('portal::error', $this->data($who, ['title' => 'Action impossible', 'message' => $refused->getMessage()]), 422);
        }

        return new RedirectResponse('/portal/subscriptions');
    }

    public function subscribe(Request $request, string $planCode): RedirectResponse|Response
    {
        $who = $this->who($request);

        try {
            $this->workspace->subscribe($who, $planCode, $request->string('nonce')->toString());
        } catch (PortalActionRefused $refused) {
            return response()->view('portal::error', $this->data($who, ['title' => 'Action impossible', 'message' => $refused->getMessage()]), 422);
        }

        // ADR-0136 §1 — the click is not a bill: the order waits on the
        // page of the subscription, where the customer asks for his
        // invoice or abandons the order.
        return new RedirectResponse('/portal/subscriptions');
    }

    /**
     * ADR-0136 §2 — the customer asks for his bill: the first invoice of
     * the contract is issued and the period starts on that day.
     */
    public function issueInvoice(Request $request, string $subscriptionId): RedirectResponse|Response
    {
        $who = $this->who($request);

        try {
            $invoiceId = $this->workspace->issueFirstInvoice($who, $subscriptionId);
        } catch (PortalActionRefused $refused) {
            return response()->view('portal::error', $this->data($who, ['title' => 'Action impossible', 'message' => $refused->getMessage()]), 422);
        }

        // The document the customer just asked for.
        return new RedirectResponse('/portal/invoices/'.$invoiceId);
    }

    /**
     * ADR-0136 §3 — the customer abandons his order, before it has any
     * invoice.
     */
    public function abandonOrder(Request $request, string $subscriptionId): RedirectResponse|Response
    {
        $who = $this->who($request);

        try {
            $this->workspace->abandonOrder($who, $subscriptionId);
        } catch (PortalActionRefused $refused) {
            return response()->view('portal::error', $this->data($who, ['title' => 'Action impossible', 'message' => $refused->getMessage()]), 422);
        }

        return new RedirectResponse('/portal/subscriptions');
    }

    public function keepRenewing(Request $request, string $subscriptionId): RedirectResponse|Response
    {
        $who = $this->who($request);

        try {
            $this->workspace->keepRenewing($who, $subscriptionId);
        } catch (PortalActionRefused $refused) {
            return response()->view('portal::error', $this->data($who, ['title' => 'Action impossible', 'message' => $refused->getMessage()]), 422);
        }

        return new RedirectResponse('/portal/subscriptions');
    }

    public function renew(Request $request, string $subscriptionId): RedirectResponse|Response
    {
        $who = $this->who($request);

        try {
            $this->workspace->renew($who, $subscriptionId, $request->string('nonce')->toString());
        } catch (PortalActionRefused $refused) {
            return response()->view('portal::error', $this->data($who, ['title' => 'Action impossible', 'message' => $refused->getMessage()]), 422);
        }

        // ADR-0136 §1 — a renewal is a click like any other: the new
        // contract is an order, and the customer asks for his invoice on
        // the page of the subscription.
        return new RedirectResponse('/portal/subscriptions');
    }

    /**
     * ADR-0134 §4 — the customer abandons an order: the invoice is
     * annulled, the pack it carried grants nothing.
     */
    public function abandon(Request $request, string $invoiceId): RedirectResponse|Response
    {
        $who = $this->who($request);

        // A thing that belongs to another customer is **not found**,
        // never told apart from one that does not exist (G15).
        if (! Str::isUuid($invoiceId) || $this->workspace->invoice($who, $invoiceId) === null) {
            return $this->notFound($who);
        }

        try {
            $this->workspace->abandonInvoice($who, $invoiceId);
        } catch (PortalActionRefused $refused) {
            return response()->view('portal::error', $this->data($who, ['title' => 'Action impossible', 'message' => $refused->getMessage()]), 422);
        }

        return new RedirectResponse('/portal/invoices');
    }

    public function usage(Request $request): View
    {
        $who = $this->who($request);

        return $this->page('portal::usage', $who, ['usage' => $this->workspace->usage($who)]);
    }

    /**
     * ADR-0119 §3 — le client achète un pack du catalogue.
     *
     * La facture produite est affichée au client, avec le chemin de
     * paiement qui existe déjà : il règle dans « Factures », comme
     * toutes les autres factures (ADR-0075 §5).
     */
    public function buyPack(Request $request): RedirectResponse|Response
    {
        $who = $this->who($request);

        try {
            $purchase = $this->workspace->buyPack(
                $who,
                $request->string('pack')->toString(),
                $request->string('nonce')->toString(),
            );
        } catch (PortalActionRefused $refused) {
            return response()->view('portal::error', $this->data($who, [
                'title' => 'Rechargement impossible',
                'message' => $refused->getMessage(),
            ]), 422);
        }

        return new RedirectResponse('/portal/invoices/'.$purchase->invoiceId);
    }

    public function cancel(Request $request, string $subscriptionId): RedirectResponse|Response
    {
        $who = $this->who($request);

        try {
            $this->workspace->cancelAtPeriodEnd($who, $subscriptionId);
        } catch (PortalActionRefused $refused) {
            return response()->view('portal::error', $this->data($who, ['title' => 'Action impossible', 'message' => $refused->getMessage()]), 422);
        }

        return new RedirectResponse('/portal/subscriptions');
    }

    public function logout(Request $request): Response
    {
        $this->sessions->end($this->who($request));

        $response = response()->view('portal::signed-out', [], 200);
        $response->headers->setCookie(PortalCookie::forget($request));

        return $response;
    }

    private function who(Request $request): PortalPrincipal
    {
        /** @var PortalPrincipal $principal */
        $principal = $request->attributes->get(AuthenticatePortal::ATTRIBUTE);

        return $principal;
    }

    /**
     * Where to send the browser back: a path of **this** site, and
     * nothing else. A foreign address would turn the theme into a
     * redirector.
     */
    private function safeReturn(Request $request): string
    {
        $path = $request->string('return')->toString();

        if (preg_match('~^/[A-Za-z0-9/_.\-?=&%#]*$~', $path) !== 1 || str_starts_with($path, '//')) {
            return '/portal';
        }

        return $path;
    }

    /**
     * @param view-string $view
     * @param array<string, mixed> $extra
     */
    private function page(string $view, PortalPrincipal $who, array $extra): View
    {
        // ADR-0134 §3 — the theme chooser sends the customer back to the
        // page they are on. Only a page of the session may echo the
        // address it was asked for: it is the customer's own address.
        return view($view, $this->data($who, $extra + ['themeReturn' => request()->getRequestUri()]));
    }

    private function notFound(PortalPrincipal $who): Response
    {
        return response()->view('portal::error', $this->data($who, [
            'title' => 'Introuvable',
            'message' => 'Cette page n\'existe pas ou ne vous est pas accessible.',
        ]), 404);
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function data(PortalPrincipal $who, array $extra): array
    {
        return $extra + [
            'principal' => $who,
            'csrf' => $this->sessions->csrfToken($who),
            // ADR-0134 §3 — where the theme chooser sends the customer back.
            //
            // A page that answers "not found" — or that refuses a gesture —
            // must **not** echo the identifier it was asked about: the
            // answer given for a resource of another customer and the one
            // given for a resource that never existed have to be the same,
            // byte for byte (G-15). Those pages send the customer back to
            // the dashboard, which says nothing about anything.
            'themeReturn' => '/portal',
        ];
    }
}
