<?php

declare(strict_types=1);

namespace Core\Portal\Presentation\Http;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * ADR-0134 §3 — the theme the customer chose: light or dark.
 *
 * The portal ships **no JavaScript** (ADR-0075 §Security: the CSP is
 * `default-src 'none'`). A theme that follows the system alone leaves
 * the customer with whatever their operating system decided; a theme
 * that follows a click needs a script.
 *
 * There is a third way, and it is the one used here: the choice travels
 * in a **cookie**, the server writes it on `<html data-theme="…">`, and
 * the stylesheet branches on that attribute. The click is a form — a
 * `POST` with the portal's own CSRF token — and the browser follows the
 * redirect. No script, no inline style, nothing that the CSP refuses.
 *
 * The third state is *automatic*: no attribute at all, and the stylesheet
 * follows `prefers-color-scheme` as it always did.
 */
final class PortalTheme
{
    public const LIGHT = 'light';

    public const DARK = 'dark';

    /** How long the customer keeps the theme they chose: one year. */
    private const LIFETIME_SECONDS = 31_536_000;

    /**
     * The theme the customer chose, or `null` when they never chose one
     * (the stylesheet then follows the operating system).
     */
    public static function current(Request $request): ?string
    {
        $value = $request->cookie(self::cookieName($request));

        if (! is_string($value)) {
            return null;
        }

        return in_array($value, [self::LIGHT, self::DARK], true) ? $value : null;
    }

    /**
     * The cookie that carries the choice.
     *
     * Over HTTPS it carries the `__Host-` prefix (Secure, Path=/, no
     * Domain): the browser itself refuses to let a sibling subdomain
     * write it. Plain HTTP is allowed only for local development, where
     * the prefix cannot be honoured.
     */
    public static function cookieName(Request $request): string
    {
        return $request->isSecure() ? '__Host-portal-theme' : 'portal-theme';
    }

    /**
     * The cookie that carries a choice — or that forgets it, when the
     * customer goes back to "automatic".
     */
    public static function make(Request $request, string $theme): Cookie
    {
        return new Cookie(
            self::cookieName($request),
            $theme,
            time() + self::LIFETIME_SECONDS,
            '/',
            null,
            $request->isSecure(),
            true,
            false,
            Cookie::SAMESITE_LAX,
        );
    }

    public static function forget(Request $request): Cookie
    {
        return new Cookie(self::cookieName($request), '', 1, '/', null, $request->isSecure(), true, false, Cookie::SAMESITE_LAX);
    }
}
