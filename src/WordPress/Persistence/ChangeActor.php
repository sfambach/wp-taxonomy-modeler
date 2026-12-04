<?php declare(strict_types=1);

namespace Taxmod\WordPress\Persistence;

use Taxmod\Core\Model\ActorKind;

/**
 * Says for the running request who stands behind a change — a person, an AI agent or a process — and by which way ([D-1698](../../../docs/NewConcept/90-decision-log.md), gap-B S4).
 *
 * ```mermaid
 * flowchart TD
 *   R["request"] --> J{"cron or WP-CLI?"}
 *   J -->|yes| P["process · cron hook / CLI command"]
 *   J -->|no| A{"REST route of an AI adapter?"}
 *   A -->|yes| K["ai · route namespace · ability"]
 *   A -->|no| W{"application password?"}
 *   W -->|yes| P2["process · app password name · ability"]
 *   W -->|no| U{"logged-in user?"}
 *   U -->|yes| H["human · ability"]
 *   U -->|no| P3["process · route"]
 * ```
 *
 * ⚠️ **The AI is told apart by the way it comes in, not by the user.** *Measured 2026-12-04 on the live site: the connector signs in
 * through OAuth of the MCP adapter as the administrator himself (user 1, no API token, no application password). A mark on the user
 * would make every click of his an AI change; the route of the adapter is the one thing only the agent uses.*
 *
 * ⚠️ *An application password is a script, not a person at a screen — so it is a process, named by the password's label.*
 *
 * @see docs/NewConcept/90-decision-log.md D-296
 */
final class ChangeActor
{
    /** `apply_filters(AI_ROUTES_FILTER, [...])`: REST route prefixes through which an AI agent comes in. */
    public const AI_ROUTES_FILTER = 'taxmod_ai_routes';

    /** Easy MCP AI and the WordPress MCP adapter. */
    private const AI_ROUTES = ['/easy-mcp-ai/', '/mcp/'];

    private const VIA_LENGTH = 100;

    private static ?string $route = null;

    private static ?string $ability = null;

    private static ?string $appPassword = null;

    private static ?int $confirmedBy = null;

    /** *`mixed` in the hooks: WordPress hands over whatever another plugin passed along; each is checked before use.* */
    public static function boot(): void
    {
        add_action('application_password_did_authenticate', static function (mixed $user, mixed $item): void {
            self::$appPassword ??= is_array($item) ? (string) ($item['name'] ?? '') : '';
        }, 10, 2);
        add_filter('rest_request_before_callbacks', static function (mixed $response, mixed $handler, mixed $request): mixed {
            if ($request instanceof \WP_REST_Request) {
                self::$route ??= $request->get_route();
            }

            return $response;
        }, 10, 3);
        // *The outermost ability is the one that was asked for; abilities it calls inside are its own business.*
        add_action('wp_before_execute_ability', static function (string $name): void {
            self::$ability ??= $name;
        }, 10, 1);
    }

    /**
     * Run `$work` as confirmed by a person: the changes it writes name that person as the one who accepted them (e.g. «Übernehmen» of
     * an AI proposal).
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public static function confirming(int $userId, callable $work): mixed
    {
        $before            = self::$confirmedBy;
        self::$confirmedBy = $userId > 0 ? $userId : null;

        try {
            return $work();
        } finally {
            self::$confirmedBy = $before;
        }
    }

    /** @return array{kind: ActorKind, via: ?string, confirmed_by: ?int} */
    public static function now(): array
    {
        [$kind, $via] = self::resolve();

        return [
            'kind'         => $kind,
            'via'          => $via === null || $via === '' ? null : mb_substr($via, 0, self::VIA_LENGTH),
            'confirmed_by' => self::$confirmedBy,
        ];
    }

    /** Forget what this request has seen; for a long-running process that serves several requests, and for the checks. */
    public static function reset(): void
    {
        self::$route = self::$ability = self::$appPassword = null;
        self::$confirmedBy = null;
    }

    /** @return array{0: ActorKind, 1: ?string} */
    private static function resolve(): array
    {
        if (wp_doing_cron()) {
            // *wp-cron.php calls each due hook with do_action_ref_array, so the hook is the outermost action that runs.*
            $hook = $GLOBALS['wp_current_filter'][0] ?? '';

            return [ActorKind::Process, 'cron: ' . ($hook !== '' ? $hook : 'wp-cron')];
        }

        if (defined('WP_CLI') && WP_CLI) {
            return [ActorKind::Process, 'wp-cli: ' . self::cliCommand()];
        }

        $route = self::$route ?? '';

        if ($route !== '' && self::isAiRoute($route)) {
            return [ActorKind::Ai, self::join(explode('/', trim($route, '/'))[0], self::$ability)];
        }

        if (self::$appPassword !== null) {
            return [ActorKind::Process, self::join('app password: ' . self::$appPassword, self::$ability)];
        }

        if (get_current_user_id() > 0) {
            return [ActorKind::Human, $route !== '' ? self::$ability : null];
        }

        return [ActorKind::Process, self::join($route !== '' ? 'rest: ' . $route : 'request', self::$ability)];
    }

    private static function isAiRoute(string $route): bool
    {
        $prefixes = apply_filters(self::AI_ROUTES_FILTER, self::AI_ROUTES);

        foreach (is_array($prefixes) ? $prefixes : [] as $prefix) {
            if (is_string($prefix) && $prefix !== '' && str_starts_with($route . '/', $prefix)) {
                return true;
            }
        }

        return false;
    }

    private static function cliCommand(): string
    {
        if (class_exists('\WP_CLI') && method_exists('\WP_CLI', 'get_runner')) {
            $arguments = \WP_CLI::get_runner()->arguments ?? [];

            return implode(' ', array_slice(is_array($arguments) ? $arguments : [], 0, 2));
        }

        return basename((string) ($_SERVER['argv'][0] ?? 'cli'));
    }

    private static function join(string $way, ?string $ability): string
    {
        return $ability === null ? $way : $way . ' · ' . $ability;
    }
}
