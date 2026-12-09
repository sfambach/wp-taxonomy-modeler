<?php declare(strict_types=1);

namespace Taxmod\Core\Import;

/**
 * The firms an order's «Plattform» may name once the field is a reference ([D-1487](../../../docs/NewConcept/90-decision-log.md)):
 * a source still says «AliExpress», the model keeps the firm record it means.
 *
 * ⚠️ *A name names a firm when exactly one firm has it as its own word, case ignored — the rule of D-1484. Otherwise, and only
 * for the platform, when exactly one firm's word begins with it as a whole word: the mail readers say «Mouser», the firm is
 * «Mouser Electronics» (Prüftor 2026-11-19). None or two and the name names nothing: the field stays empty rather than
 * pointing at a guess. Import, order key and the data change all resolve here.*
 *
 * @see docs/pakete/import/konzept.md §3.6
 */
final class PlatformFirms
{
    /** @var array<string, int> lower-case word => firm id, only the unambiguous ones */
    private array $byWord = [];

    /** @var array<int, array<string, int>> marketplace id => lower-case seller name => seller id (D-1739) */
    private array $sellersByMarket = [];

    /**
     * @param array<int, string>              $words        firm record id => its own word — never a seller
     * @param array<int, array{0: string, 1: int}> $sellers seller record id => [name, marketplace firm id] (D-1739)
     * @param list<int>                       $marketplaces the firms a seller may sit under — the choice of «Marktplatz»
     */
    public function __construct(private readonly array $words, private readonly array $sellers = [], private readonly array $marketplaces = [])
    {
        foreach ($sellers as $id => [$name, $market]) {
            $key = self::key($name);

            // *Two sellers with one name under one marketplace: the older one is found — the data act leaves none (D-1739).*
            if ($key !== '' && ! isset($this->sellersByMarket[$market][$key])) {
                $this->sellersByMarket[$market][$key] = (int) $id;
            }
        }

        $seen = [];

        foreach ($words as $id => $word) {
            $key = self::key($word);

            if ($key !== '') {
                $seen[$key][] = (int) $id;
            }
        }

        foreach ($seen as $key => $ids) {
            if (count($ids) === 1) {
                $this->byWord[$key] = $ids[0];
            }
        }
    }

    public function idOf(string $name): ?int
    {
        $key = self::key($name);

        if ($key === '' || isset($this->byWord[$key])) {
            return $key === '' ? null : $this->byWord[$key];
        }

        $hits = [];

        foreach ($this->words as $id => $word) {
            if (preg_match('/^' . preg_quote($key, '/') . '(?![\p{L}\p{N}])/u', self::key($word)) === 1) {
                $hits[] = (int) $id;
            }
        }

        return count($hits) === 1 ? $hits[0] : null;
    }

    /**
     * The firm's own word; `null` for an id that is no firm of the field. A seller (D-1739) answers with its marketplace's word —
     * the platform is calculated, so an order keeps its key «platform|number» whether «Händler» names the marketplace or a seller.
     */
    public function wordOf(int $id): ?string
    {
        return isset($this->sellers[$id]) ? ($this->words[$this->sellers[$id][1]] ?? null) : ($this->words[$id] ?? null);
    }

    /** D-1739: the seller's name; `null` for a firm or an unknown id. */
    public function sellerName(int $id): ?string
    {
        return $this->sellers[$id][0] ?? null;
    }

    /** D-1739: whether sellers sit under this firm — it is one of the choices of «Marktplatz». */
    public function isMarketplace(int $id): bool
    {
        return in_array($id, $this->marketplaces, true);
    }

    /** D-1739: the seller of this name under this marketplace, case and outer spaces ignored; `null` when none is there yet. */
    public function sellerOf(int $marketplace, string $name): ?int
    {
        return $this->sellersByMarket[$marketplace][self::key($name)] ?? null;
    }

    /**
     * What both sides of a lookup are compared by: the firm's word for a name that names one, '' for one that names none —
     * an order whose field is empty is the one such a name was written to.
     */
    public function canonical(string $name): string
    {
        $id = $this->idOf($name);

        return $id === null ? '' : (string) $this->wordOf($id);
    }

    private static function key(string $word): string
    {
        return mb_strtolower(trim($word));
    }
}
