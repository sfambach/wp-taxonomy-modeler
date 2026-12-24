<?php declare(strict_types=1);

namespace Taxmod\WordPress;

/**
 * The one table of rights and the roles that carry them (D-1585): each right is a `taxmod_*` capability. The modeller
 * holds only the rights of the data — see, write, shape, configure; a process right and the role that carries it belong
 * to its module, which adds them through {@see self::FILTER} and {@see self::ROLES_FILTER} (D-1632). Every handler
 * checks its concrete right — the same one its menu entry or action names, so a person sees only what they may do (D-1586).
 *
 * ```mermaid
 * flowchart LR
 *   T["Rights::table() + taxmod_rights"] --> A["administrator: all but app_only (user_has_cap)"]
 *   O["Rights::roles() + taxmod_user_roles"] --> R["roles (ensureRoles)"]
 *   R --> C["current_user_can(right)"]
 *   A --> C
 * ```
 *
 * @see docs/NewConcept/90-decision-log.md D-1585, D-1586, D-1632, D-1693
 * @see docs/pakete/rechte/umzug.md
 */
final class Rights
{
    /** `apply_filters(FILTER, [])`: a module's own rights, capability => label (D-1585). */
    public const FILTER = 'taxmod_rights';

    /** `apply_filters(ROLES_FILTER, [])`: a module's own roles, slug => ['name' => words, 'rights' => list] (D-1632). */
    public const ROLES_FILTER = 'taxmod_user_roles';

    /** See taxmod, choose and print — printing is no right of its own, it belongs here (his word 23.11.: «Drucken ist eine Cloud-Funktion»). */
    public const VIEW = 'taxmod_view';
    public const WRITE_DATA = 'taxmod_write_data';
    public const MODEL = 'taxmod_model';
    public const CONFIGURE = 'taxmod_configure';

    /** Change many records at once: every bulk action that is not mere seeing (D-1693 (2)); a right of its own, in no base role. */
    public const BULK = 'taxmod_bulk';

    /** The special role that carries {@see self::BULK}; stacked on another role. Not named like the right — WordPress reads a role's name as a capability. */
    public const BULK_ROLE = 'taxmod_mass_change';

    /** The taxmod user: lands in taxmod in full screen, never in wp-admin. Given per person, never to the administrator by itself. */
    public const APP_ONLY = 'taxmod_app_only';

    /** Who holds every right: the administrator — nobody locks themselves out. */
    private const ADMINISTRATOR = 'manage_options';

    /** Rewritten when the table changes, so the roles follow the code deterministically (CD-6). */
    public const ROLES_VERSION_OPTION = 'taxmod_roles_version';

    public const DATA_WRITER_ROLE = 'taxmod_data_writer';

    /** The modeller's own role slugs — no rights, never granted by {@see self::grant()}. */
    private const OWN_ROLES = ['taxmod_read_only', self::DATA_WRITER_ROLE, self::BULK_ROLE];

    /** @var array<string, string>|null */
    private static ?array $all = null;

    /** @return array<string, string> capability => label, the modeller's own */
    public static function table(): array
    {
        return [
            self::VIEW        => __('See, choose and print', 'taxmod'),
            self::WRITE_DATA  => __('Create and change records', 'taxmod'),
            self::MODEL       => __('Shape the model: nodes and fields', 'taxmod'),
            self::CONFIGURE   => __('Configuration, cleanup and backup', 'taxmod'),
            self::BULK        => __('Change many records at once', 'taxmod'),
            self::APP_ONLY    => __('Only taxmod, in full screen', 'taxmod'),
        ];
    }

    /** @return array<string, string> the table and what the modules add, capability => label */
    public static function all(): array
    {
        if (self::$all !== null) {
            return self::$all;
        }

        $added = apply_filters(self::FILTER, []);
        $all   = self::table();

        foreach (is_array($added) ? $added : [] as $right => $label) {
            if (is_string($right) && str_starts_with($right, 'taxmod_') && ! isset($all[$right])) {
                $all[$right] = (string) $label;
            }
        }

        // Cached only once every module had its chance to add its rights.
        if (did_action('init')) {
            self::$all = $all;
        }

        return $all;
    }

    /**
     * The roles: the modeller's own and what the modules add (D-1585, D-1632); several roles add up. A module's role is
     * taken only with a `taxmod_` slug the modeller does not ship and `taxmod_` rights — never «only taxmod». A right of
     * another module may stand in it although that module is off: the role «shipping and sales» spans two modules.
     *
     * @return array<string, array{name: string, rights: list<string>}>
     */
    public static function roles(): array
    {
        $roles = [
            'taxmod_read_only'   => ['name' => __('Taxmod: Read only', 'taxmod'), 'rights' => [self::VIEW]],
            // D-936: the machine user (auto_einkauf); reading came with writing before, so it keeps it.
            self::DATA_WRITER_ROLE => ['name' => __('Taxonomy Modeller: write records', 'taxmod'), 'rights' => [self::VIEW, self::WRITE_DATA]],
            self::BULK_ROLE        => ['name' => __('Taxmod: Mass change', 'taxmod'), 'rights' => [self::VIEW, self::BULK]],
        ];
        $added = apply_filters(self::ROLES_FILTER, []);

        foreach (is_array($added) ? $added : [] as $slug => $role) {
            $rights = is_array($role) && is_array($role['rights'] ?? null) ? array_values($role['rights']) : [];
            $valid  = $rights !== [] && array_filter($rights, static fn (mixed $right): bool => ! is_string($right) || ! str_starts_with($right, 'taxmod_') || $right === self::APP_ONLY) === [];

            if (is_string($slug) && str_starts_with($slug, 'taxmod_') && ! isset($roles[$slug]) && $valid && is_string($role['name'] ?? null)) {
                $roles[$slug] = ['name' => $role['name'], 'rights' => $rights];
            }
        }

        return $roles;
    }

    /** Whether this person is the administrator, who holds every right and is never a taxmod user (D-1585). */
    public static function isAdministrator(\WP_User $user): bool
    {
        return $user->has_cap(self::ADMINISTRATOR);
    }

    /**
     * `user_has_cap`: the administrator holds every right of the table and the modules, but not «only taxmod».
     * Stage 2.0 item N28: only the asked `taxmod_` rights are granted, by their key — the labels of {@see self::all()} are
     * translated, and this filter runs before `after_setup_theme`, which loaded every module's texts too early. The modeller's
     * own role slugs are no rights (WordPress reads a role's name as a capability); a module's right may share its slug with
     * its role («taxmod_purchase», «taxmod_manufacture») and is granted.
     *
     * @param array<string, bool> $allcaps
     * @param list<string>        $caps the rights asked
     * @return array<string, bool>
     */
    public static function grant(array $allcaps, array $caps = []): array
    {
        if (empty($allcaps[self::ADMINISTRATOR])) {
            return $allcaps;
        }

        foreach ($caps as $right) {
            if (is_string($right) && str_starts_with($right, 'taxmod_') && $right !== self::APP_ONLY && ! in_array($right, self::OWN_ROLES, true)) {
                $allcaps[$right] = true;
            }
        }

        return $allcaps;
    }

    /**
     * The roles stand exactly as {@see self::roles()} says, once per change of it: missing roles are added, a role's
     * `taxmod_*` capabilities follow it, anything else it carries stays. No role is ever removed (D-1585 gate, point 4) —
     * a role whose module is switched off keeps what it had. Asked on `admin_init`, so a module's new role stands without
     * a modeller release; unchanged it costs one stored option.
     */
    public static function ensureRoles(): void
    {
        $roles   = self::roles();
        $version = md5((string) wp_json_encode(array_map(static fn (array $role): array => $role['rights'], $roles)));

        if (get_option(self::ROLES_VERSION_OPTION, '') === $version) {
            return;
        }

        foreach ($roles as $slug => $role) {
            $existing = get_role($slug);

            if ($existing === null) {
                add_role($slug, $role['name'], ['read' => true, ...array_fill_keys($role['rights'], true)]);

                continue;
            }

            $existing->add_cap('read');

            foreach (array_keys($existing->capabilities) as $capability) {
                if (str_starts_with((string) $capability, 'taxmod_') && ! in_array($capability, $role['rights'], true)) {
                    $existing->remove_cap((string) $capability);
                }
            }

            foreach ($role['rights'] as $right) {
                $existing->add_cap($right);
            }
        }

        update_option(self::ROLES_VERSION_OPTION, $version, true);
    }
}
