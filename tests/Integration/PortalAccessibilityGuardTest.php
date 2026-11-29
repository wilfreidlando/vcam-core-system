<?php

declare(strict_types=1);

namespace Tests\Integration;

use Core\Billing\Contracts\CreateInvoice;
use Core\Billing\Contracts\CreateInvoiceCommand;
use Core\Billing\Contracts\CreatePlan;
use Core\Billing\Contracts\CreatePlanCommand;
use Core\Billing\Contracts\CreatePlanVersion;
use Core\Billing\Contracts\CreatePlanVersionCommand;
use Core\Billing\Contracts\InvoiceLineInput;
use Core\Billing\Contracts\IssueInvoice;
use Core\Billing\Contracts\IssueInvoiceCommand;
use Core\Billing\Contracts\PublishPlanVersion;
use Core\Billing\Contracts\PublishPlanVersionCommand;
use Core\Billing\Contracts\UpsertCustomer;
use Core\Billing\Contracts\UpsertCustomerCommand;
use Core\Identity\Contracts\CreateOrganization;
use Core\Identity\Contracts\CreateOrganizationCommand;
use Core\Identity\Contracts\CreateProject;
use Core\Identity\Contracts\CreateProjectCommand;
use Core\Identity\Contracts\IssueApiKey;
use Core\Identity\Contracts\IssueApiKeyCommand;
use DOMDocument;
use DOMElement;
use DOMText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The three gaps the axe-core pass of 2026-11-29 left in the customer
 * portal: the contrast of the quiet inks, the content that belonged to no
 * landmark (`region`), and a list of definitions that carried a paragraph
 * (`definition-list`).
 *
 * The audit ran in a real browser; these tests are its **durable** form:
 * they read the same stylesheet and the same rendered pages, so a
 * regression is caught by the suite and not by the next manual pass.
 */
final class PortalAccessibilityGuardTest extends TestCase
{
    use RefreshDatabase;

    private const PAGES = [
        'accueil' => '/portal',
        'abonnement' => '/portal/subscriptions',
        'offres' => '/portal/plans',
        'factures' => '/portal/invoices',
        'paiements' => '/portal/payments',
        'utilisation' => '/portal/usage',
        'profil' => '/portal/profile',
    ];

    /** The detail of a bill — a page of its own, with its own view. */
    private const INVOICE_PATH = '/portal/invoices/{id}';

    #[Test]
    public function the_quiet_inks_hold_their_contrast_on_both_themes(): void
    {
        $css = (string) file_get_contents(public_path('assets/portal/portal.css'));

        $light = $this->tokens($css, ':root');
        $dark = $this->tokens($css, 'html:not([data-theme="light"])');
        $darkExplicit = $this->tokens($css, 'html[data-theme="dark"]');

        // WCAG 2.2 AA, 1.4.3 — 4.5:1 for the small text (the quiet inks
        // carry the small uppercase labels, 11.5 px).
        foreach ([['clair', $light], ['sombre', $dark], ['sombre explicite', $darkExplicit]] as [$theme, $tokens]) {
            foreach (['--surface', '--surface-2', '--bg'] as $surface) {
                foreach (['--ink-2', '--ink-3'] as $ink) {
                    $ratio = $this->contrast($tokens[$ink], $tokens[$surface]);
                    self::assertGreaterThanOrEqual(
                        4.5,
                        $ratio,
                        sprintf('%s : %s sur %s = %.2f:1 (4.5:1 exigé)', $theme, $ink, $surface, $ratio),
                    );
                }
            }
        }
    }

    #[Test]
    public function every_page_belongs_to_a_landmark(): void
    {
        foreach ($this->pages() as $label => $html) {
            foreach ($this->contentOutsideLandmarks($html) as $offender) {
                self::fail(sprintf('%s : contenu hors repère — <%s>', $label, $offender));
            }
        }
    }

    #[Test]
    public function every_list_of_definitions_holds_only_terms_and_definitions(): void
    {
        foreach ($this->pages() as $label => $html) {
            $document = $this->document($html);

            foreach ($document->getElementsByTagName('dl') as $list) {
                foreach ($list->childNodes as $child) {
                    if (! $child instanceof DOMElement) {
                        continue;
                    }

                    $tag = strtolower($child->tagName);
                    if ($tag === 'dt' || $tag === 'dd') {
                        continue;
                    }

                    if ($tag === 'div') {
                        // A wrapper is allowed — but it holds nothing but
                        // terms and definitions.
                        foreach ($child->childNodes as $inner) {
                            if ($inner instanceof DOMElement && ! in_array(strtolower($inner->tagName), ['dt', 'dd'], true)) {
                                self::fail(sprintf('%s : <%s> dans une liste de définitions', $label, strtolower($inner->tagName)));
                            }
                        }

                        continue;
                    }

                    self::fail(sprintf('%s : <%s> dans une liste de définitions', $label, $tag));
                }
            }
        }
    }

    #[Test]
    public function the_portal_keeps_its_landmarks_and_its_skip_link(): void
    {
        $html = $this->pages()['accueil'];
        $document = $this->document($html);

        self::assertSame(1, $document->getElementsByTagName('main')->count(), 'la page a un contenu principal');
        self::assertSame(1, $document->getElementsByTagName('aside')->count(), 'le menu est un repère complémentaire');
        self::assertGreaterThanOrEqual(1, $document->getElementsByTagName('nav')->count(), 'la navigation est balisée');

        // The banner is the `<header>` that opens the page — the one that
        // carries the mobile bar. The other `<header>`s (the title of a
        // page) sit inside `<main>`: they are not landmarks, but their
        // content belongs to one.
        $banners = 0;
        foreach ($document->getElementsByTagName('header') as $header) {
            if ($header->parentNode instanceof DOMElement && strtolower($header->parentNode->tagName) === 'body') {
                $banners++;
                self::assertSame('mobilebar', $header->getAttribute('class'));
            }
        }
        self::assertSame(1, $banners, 'la barre mobile est le repère de bannière');

        // The switch lives inside the banner: it is a control, it belongs
        // to a landmark.
        $switch = $document->getElementById('nav-toggle');
        self::assertNotNull($switch);
        $ancestors = [];
        for ($node = $switch->parentNode; $node instanceof DOMElement; $node = $node->parentNode) {
            $ancestors[] = strtolower($node->tagName);
        }
        self::assertContains('header', $ancestors, 'l\'interrupteur du menu est dans la barre (un repère)');

        // The skip link: the first focusable element, pointing at the
        // content.
        $skip = null;
        foreach ($document->getElementsByTagName('a') as $anchor) {
            if (in_array('skip', explode(' ', $anchor->getAttribute('class')), true)) {
                $skip = $anchor;
                break;
            }
        }
        self::assertNotNull($skip, 'le lien d\'évitement existe');
        self::assertSame('#main', $skip->getAttribute('href'));
    }

    /**
     * The rendered pages of the portal, for one customer with a contract
     * and a bill.
     *
     * @return array<string, string>
     */
    private function pages(): array
    {
        [$token, $projectId] = $this->project(['portal:write']);
        $this->customer($projectId, 'AE0001');
        $this->plan($projectId);
        $invoiceId = $this->invoice($projectId, 'AE0001', 'Abonnement');

        $cookie = $this->loginAs($token, 'AE0001');

        $pages = [];
        foreach (self::PAGES as $label => $path) {
            $response = $this->withUnencryptedCookie('portal', $cookie)->get($path);
            $response->assertOk();
            $pages[$label] = $this->html($response);
        }

        $detail = $this->withUnencryptedCookie('portal', $cookie)->get(str_replace('{id}', $invoiceId, self::INVOICE_PATH));
        $detail->assertOk();
        $pages['facture'] = $this->html($detail);

        return $pages;
    }

    /**
     * The elements that carry content but belong to no landmark — the
     * approximation of the axe-core `region` rule the audit found.
     *
     * @return list<string>
     */
    private function contentOutsideLandmarks(string $html): array
    {
        $document = $this->document($html);
        $offenders = [];

        foreach ($document->getElementsByTagName('*') as $element) {
            $tag = strtolower($element->tagName);
            if (in_array($tag, ['html', 'head', 'body', 'script', 'style', 'title', 'meta', 'link'], true)) {
                continue;
            }

            if ($element->getAttribute('aria-hidden') === 'true') {
                continue;
            }

            if (! $this->carriesContent($element)) {
                continue;
            }

            // The skip link is exempt: it points at the content.
            if ($tag === 'a' && str_starts_with($element->getAttribute('href'), '#')) {
                continue;
            }

            if ($this->hasLandmarkAncestor($element)) {
                continue;
            }

            $offenders[] = $tag.($element->getAttribute('class') !== '' ? '.'.$element->getAttribute('class') : '');
        }

        return $offenders;
    }

    /**
     * A landmark between the element and the body: `main`, `nav`, `aside`,
     * a `header`/`footer` at the top level, a named `form`, a `section`
     * that names itself.
     */
    private function hasLandmarkAncestor(DOMElement $element): bool
    {
        for ($node = $element->parentNode; $node instanceof DOMElement; $node = $node->parentNode) {
            $tag = strtolower($node->tagName);

            if (in_array($tag, ['main', 'nav', 'aside'], true)) {
                return true;
            }

            if (in_array($tag, ['header', 'footer'], true)) {
                // Only at the top of the page (HTML-AAM).
                if ($node->parentNode instanceof DOMElement && strtolower($node->parentNode->tagName) === 'body') {
                    return true;
                }
            }

            if ($tag === 'section' && ($node->getAttribute('aria-label') !== '' || $node->getAttribute('aria-labelledby') !== '')) {
                return true;
            }

            if ($tag === 'form' && $node->getAttribute('aria-label') !== '') {
                return true;
            }

            if (strtolower($node->tagName) === 'body') {
                return false;
            }
        }

        return false;
    }

    /**
     * The element carries something a screen reader would read: text of
     * its own, or a control that has a name.
     */
    private function carriesContent(DOMElement $element): bool
    {
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMText && trim($child->textContent) !== '') {
                return true;
            }
        }

        $tag = strtolower($element->tagName);
        if (in_array($tag, ['input', 'select', 'textarea'], true)) {
            return $element->getAttribute('aria-label') !== '' || $element->getAttribute('title') !== '';
        }

        return false;
    }

    private function document(string $html): DOMDocument
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8" ?><body>'.$html.'</body>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $document;
    }

    /**
     * The CSS custom properties of one block of the stylesheet.
     *
     * @return array<string, string>
     */
    private function tokens(string $css, string $selector): array
    {
        $position = strpos($css, $selector);
        self::assertNotFalse($position, 'le bloc « '.$selector.' » est introuvable dans la feuille de style');

        $start = strpos($css, '{', $position);
        self::assertNotFalse($start);
        $end = strpos($css, '}', $start);
        self::assertNotFalse($end);

        $block = substr($css, $start + 1, $end - $start - 1);
        preg_match_all('/--([a-z0-9-]+)\s*:\s*(#[0-9a-fA-F]{6})\s*;/', $block, $matches, PREG_SET_ORDER);

        $tokens = [];
        foreach ($matches as $match) {
            $tokens['--'.$match[1]] = $match[2];
        }

        self::assertNotSame([], $tokens, 'le bloc « '.$selector.' » ne déclare aucune couleur');

        return $tokens;
    }

    /**
     * The WCAG contrast ratio between two colours.
     */
    private function contrast(string $a, string $b): float
    {
        $la = $this->luminance($a);
        $lb = $this->luminance($b);

        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }

    private function luminance(string $hex): float
    {
        $channels = [
            (int) hexdec(substr($hex, 1, 2)),
            (int) hexdec(substr($hex, 3, 2)),
            (int) hexdec(substr($hex, 5, 2)),
        ];

        $linear = array_map(static function (int $channel): float {
            $c = $channel / 255;

            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        }, $channels);

        return 0.2126 * $linear[0] + 0.7152 * $linear[1] + 0.0722 * $linear[2];
    }

    /**
     * @param \Illuminate\Testing\TestResponse<\Symfony\Component\HttpFoundation\Response> $response
     */
    private function html($response): string
    {
        // @phpstan-ignore-next-line — TestResponse::getContent() is a dynamic proxy to the underlying Symfony Response.
        $content = $response->getContent();

        return is_string($content) ? $content : '';
    }

    /**
     * @param list<string> $scopes
     * @return array{0: string, 1: string}
     */
    private function project(array $scopes): array
    {
        $organization = app(CreateOrganization::class)->create(new CreateOrganizationCommand('Org'), actor: 'service:test', correlationId: null);
        $project = app(CreateProject::class)->create(new CreateProjectCommand($organization->id, 'Projet'), actor: 'service:test', correlationId: null)->project;
        $issued = app(IssueApiKey::class)->issue(new IssueApiKeyCommand($project->id, $scopes), actor: 'service:test', correlationId: null);

        return [$issued->plaintextToken, $project->id];
    }

    private function customer(string $projectId, string $ref): void
    {
        app(UpsertCustomer::class)->upsert(new UpsertCustomerCommand(
            projectId: $projectId, externalRef: $ref, displayName: 'Soleil', email: null, phone: null,
            locale: 'fr', metadata: [], expectedVersion: null, actor: 'test', correlationId: null,
        ));
    }

    private function plan(string $projectId, string $code = 'pro'): void
    {
        app(CreatePlan::class)->create(new CreatePlanCommand(
            projectId: $projectId, code: $code, name: ucfirst($code), description: null, visibility: 'public',
            sortOrder: 0, actor: 'test', correlationId: null,
        ));
        $version = app(CreatePlanVersion::class)->createVersion(new CreatePlanVersionCommand(
            projectId: $projectId, planCode: $code, priceMinor: 25_000, currency: 'XAF', intervalUnit: 'month',
            intervalCount: 1, trialDays: 0, graceDays: 7, graceAccess: true, features: [],
            actor: 'test', correlationId: null,
        ));
        app(PublishPlanVersion::class)->publish(new PublishPlanVersionCommand(
            projectId: $projectId, planCode: $code, version: $version->version, actor: 'test', correlationId: null,
        ));
    }

    private function invoice(string $projectId, string $ref, string $description): string
    {
        $draft = app(CreateInvoice::class)->create(new CreateInvoiceCommand(
            projectId: $projectId, customerRef: $ref,
            lines: [new InvoiceLineInput(description: $description, quantity: 1, unitAmountMinor: 50_000)],
            actor: 'test', correlationId: null,
        ));

        return app(IssueInvoice::class)->issue(new IssueInvoiceCommand(
            projectId: $projectId, invoiceId: $draft->id, actor: 'test', correlationId: null,
        ))->id;
    }

    private function loginAs(string $token, string $ref): string
    {
        $url = $this->jsonString($this->postJson('/v1/portal/sessions', ['customer_ref' => $ref], ['Authorization' => "Bearer {$token}"])->assertStatus(201), 'url');
        $response = $this->get((string) parse_url($url, PHP_URL_PATH));
        $cookie = collect($response->headers->getCookies())->first(fn ($c): bool => $c->getName() === 'portal');

        return $cookie?->getValue() ?? '';
    }

    /**
     * @param \Illuminate\Testing\TestResponse<\Symfony\Component\HttpFoundation\Response> $response
     */
    private function jsonString($response, string $key): string
    {
        $value = $response->json($key);
        self::assertIsString($value);

        return $value;
    }
}
