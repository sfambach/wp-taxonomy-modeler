<?php declare(strict_types=1);

namespace Taxmod\Core\Model;

/**
 * Which pictures a record shows, the title picture first (D-1205): the old single field «Titelbild» wins while it is still
 * filled, then the ordered values of «Bilder», each attachment once. One place for every module's record head.
 *
 * @see docs/umbau-bildliste.md
 */
final class TitlePicture
{
    private const SCHEME = 'media:';

    /**
     * Every picture of a record, the title picture first, each once — what a head shows side by side (his word 2026-12-12:
     * «da könnte man ja noch mehr Bilder hinpacken»).
     *
     * @param list<string> $pictures the values of «Bilder», in their stored order
     * @return list<int> attachment ids
     */
    public static function all(?string $titleField, array $pictures): array
    {
        $out = [];

        foreach ([(string) $titleField, ...$pictures] as $value) {
            $id = str_starts_with($value, self::SCHEME) ? (int) substr($value, strlen(self::SCHEME)) : 0;

            if ($id > 0 && ! in_array($id, $out, true)) {
                $out[] = $id;
            }
        }

        return $out;
    }

    /** @param list<string> $pictures */
    public static function of(?string $titleField, array $pictures): int
    {
        return self::all($titleField, $pictures)[0] ?? 0;
    }
}
