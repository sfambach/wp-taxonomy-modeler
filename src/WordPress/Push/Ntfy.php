<?php declare(strict_types=1);

namespace Taxmod\WordPress\Push;

/**
 * The one way the modeller and its modules send a push to a phone or a service (D-1742, Prüftor 2026-12-09: «kein zweiter
 * Push-Code»): an ntfy topic on a public or own server. The print service's wake (D-1100) and the push module's messages both
 * go through here.
 *
 * ```mermaid
 * flowchart LR
 *   P["PrintService::wake"] -->|"body «1»"| N["ntfy server / topic"]
 *   M["wp_tax_notify"] -->|"JSON: title, message, click, actions"| N
 *   N --> H["phone app · print service"]
 * ```
 *
 * ⚠️ *The topic is the only secret: who knows it hears the push. It never goes to a log, a list or a URL that is logged.*
 *
 * @see https://docs.ntfy.sh/publish/
 */
final class Ntfy
{
    /** Public ntfy server; the topic is a long random name, so only who knows it hears the push. */
    public const SERVER = 'https://ntfy.sh';

    /** A new secret topic: 24 random hex digits behind a prefix. */
    public static function topic(string $prefix = 'taxmod'): string
    {
        return $prefix . '-' . bin2hex(random_bytes(12));
    }

    /** Only letters, digits, `-` and `_`, 1–64 long (ntfy's rule). */
    public static function validTopic(string $topic): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{1,64}$/', $topic) === 1;
    }

    /**
     * Sends one push. Without a message the topic gets the bare «1» the print service waits for; with one, ntfy's JSON form
     * (title, message, priority 1–5, tags, click, up to three actions).
     *
     * @param array{title?: string, message?: string, priority?: int, tags?: list<string>, click?: string, actions?: list<array<string, mixed>>} $message
     * @return bool whether the server took it; always true when not waited for
     */
    public static function send(string $topic, array $message = [], string $server = '', string $token = '', bool $wait = false): bool
    {
        if (! self::validTopic($topic)) {
            return false;
        }

        $server  = untrailingslashit($server === '' ? self::SERVER : $server);
        $headers = $token === '' ? [] : ['Authorization' => 'Bearer ' . $token];

        if ($message === []) {
            $response = wp_remote_post($server . '/' . rawurlencode($topic), ['body' => '1', 'headers' => $headers, 'blocking' => $wait, 'timeout' => $wait ? 5 : 2]);
        } else {
            $response = wp_remote_post($server, [
                'body'     => (string) wp_json_encode(['topic' => $topic] + $message),
                'headers'  => $headers + ['Content-Type' => 'application/json'],
                'blocking' => $wait,
                'timeout'  => $wait ? 5 : 2,
            ]);
        }

        if (! $wait) {
            return true;
        }

        return ! is_wp_error($response) && (int) wp_remote_retrieve_response_code($response) === 200;
    }
}
