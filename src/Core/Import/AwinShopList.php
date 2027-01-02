<?php declare(strict_types=1);

namespace Taxmod\Core\Import;

/**
 * Plan 2.0 item 48 «Generisches Awin-Modul» (provisional): the further Awin shops named on the settings page — each a name and
 * the key it is kept under. Pure: makes the key from the name, refuses a name another module or entry already holds, and
 * reads the stored list back whatever it holds.
 */
final class AwinShopList
{
    /** Shops that have a module of their own; their name here would show the offers twice. */
    public const OWN_MODULES = ['conrad', 'reichelt'];

    /** «Pollin Electronic» → «pollin-electronic»: lower case, letters and digits, a dash between words. */
    public static function slug(string $name): string
    {
        $plain = strtr(mb_strtolower(trim($name)), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);

        return trim((string) preg_replace('/[^a-z0-9]+/', '-', $plain), '-');
    }

    /**
     * The list with one more shop, or why not.
     *
     * @param list<array{slug: string, merchant: string}> $shops
     * @param list<string>                                $taken tab keys other modules hold
     * @return array{0: list<array{slug: string, merchant: string}>, 1: string|null} the list, the reason it stays as it was
     */
    public static function add(array $shops, string $name, array $taken = []): array
    {
        $name = trim($name);
        $slug = self::slug($name);

        if ($slug === '') {
            return [$shops, 'empty'];
        }

        if (in_array($slug, self::OWN_MODULES, true) || in_array($slug, $taken, true)) {
            return [$shops, 'own_module'];
        }

        if (in_array($slug, array_column($shops, 'slug'), true)) {
            return [$shops, 'twice'];
        }

        return [[...$shops, ['slug' => $slug, 'merchant' => $name]], null];
    }

    /**
     * @param list<array{slug: string, merchant: string}> $shops
     * @param list<string>                                $slugs
     * @return list<array{slug: string, merchant: string}>
     */
    public static function remove(array $shops, array $slugs): array
    {
        return array_values(array_filter($shops, static fn (array $shop): bool => ! in_array($shop['slug'], $slugs, true)));
    }

    /** @return list<array{slug: string, merchant: string}> what the option holds, each entry checked */
    public static function read(mixed $stored): array
    {
        $out = [];

        foreach (is_array($stored) ? $stored : [] as $shop) {
            $slug     = is_array($shop) ? self::slug((string) ($shop['slug'] ?? '')) : '';
            $merchant = is_array($shop) ? trim((string) ($shop['merchant'] ?? '')) : '';

            if ($slug !== '' && $merchant !== '' && ! in_array($slug, array_column($out, 'slug'), true)) {
                $out[] = ['slug' => $slug, 'merchant' => $merchant];
            }
        }

        return $out;
    }

    /** The wp-config.php constant that may hold a shop's feed address: TAXMOD_AWIN_FEED_POLLIN_ELECTRONIC. */
    public static function constant(string $slug): string
    {
        return 'TAXMOD_AWIN_FEED_' . strtoupper(str_replace('-', '_', $slug));
    }
}
