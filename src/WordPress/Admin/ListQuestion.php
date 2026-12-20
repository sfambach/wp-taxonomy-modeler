<?php declare(strict_types=1);

namespace Taxmod\WordPress\Admin;

/**
 * An act goes back to its list with the list's question — search, column filters, order (D-1462) — in one place for every module.
 *
 * Stefan 2026-12-20: «wenn ich hier Buchen mache, dann wird die Seite neu geladen nach jedem einzelnen Buchen … dass der Filter
 * jedes Mal verschwindet». A module's handler sends the person back by an address of its own, which lacks the question that
 * `assets/list-head.js` keeps in the page's address. `assets/live.js` names that address as the form's referer when it is sent;
 * the redirect of the act then carries the question over, when it goes back to the same view and does not ask one of its own.
 *
 * ```mermaid
 * flowchart LR
 *   L[list ?s=…&f[…]] -->|POST, _wp_http_referer = address now| H[module handler] -->|wp_redirect: same page + module| B[list ?msg=…&s=…&f[…]]
 * ```
 *
 * One request, and a message the handler left for the next page (`ListPage::fail`) is read there as before.
 */
final class ListQuestion
{
    /** The parameters of a list's question as `list-head.js` writes them into the address. */
    private const NAMES = ['s', 'orderby', 'order', 'f'];

    public static function keep(string $location): string
    {
        if (! is_admin() || strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
            return $location;
        }

        $referer = (string) wp_get_referer();

        return $referer === '' ? $location : self::carried($location, $referer);
    }

    /** The redirect with the question of the page the act was sent from, if both are the same view. */
    public static function carried(string $location, string $from): string
    {
        $to   = self::queryOf($location);
        $then = self::queryOf($from);

        if (($to['page'] ?? '') === '' || ($to['page'] ?? null) !== ($then['page'] ?? null) || ($to['module'] ?? null) !== ($then['module'] ?? null)) {
            return $location;
        }

        foreach (self::NAMES as $name) {
            if (array_key_exists($name, $to)) {
                return $location;
            }
        }

        $question = array_intersect_key($then, array_flip(self::NAMES));
        $question = array_filter($question, static fn (mixed $value): bool => $value !== '' && $value !== []);

        return $question === [] ? $location : add_query_arg(urlencode_deep($question), $location);
    }

    /** @return array<string, mixed> `mixed`: a parameter may be a list (`f[…]`) */
    private static function queryOf(string $url): array
    {
        $query = (string) wp_parse_url($url, PHP_URL_QUERY);
        $out   = [];

        parse_str($query, $out);

        return $out;
    }
}
