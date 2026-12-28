<?php declare(strict_types=1);

namespace Taxmod\Core\Service;

use Taxmod\Core\Addon\SubstituteRule;
use Taxmod\Core\Model\ReferenceSpace;
use Taxmod\Core\Model\RelationRecord;

/**
 * Whether two records carry the same key values of their category (D-1540): the fields the category names in its computed
 * name, a quantity with unit compared in its base unit — 100 Ω and 0,1 kΩ are the same, 100 Ω and 100 kΩ are not.
 *
 * ```mermaid
 * flowchart LR
 *   R[record] -->|key fields| V[values]
 *   V -->|part| P[part values]
 *   P -->|node with conversion| F["× factor + offset"]
 *   F --> K[key]
 * ```
 *
 * ⚠️ *INFERRED (Prüftor 21.11.): the key fields are the parts of the field the category computes its name from
 * (`composed_of`), so maker and part number never count. A category that names none has no key, and a record without a key
 * matches nothing. A node a part points at that carries a conversion (a prefix, a unit with a factor) is folded into the
 * part's number and leaves the key, so «100 Ω» and «0,1 kΩ» meet; a unit without a conversion (Ohm) stays in the key.*
 *
 * D-1619 F2 (Stefan 01.12. 13:47): each key field may carry a {@see SubstituteRule} as data — «any value» leaves it out (the part
 * number some categories name in their name), «at least» / «at most» compare the quantity, «nearest» offers a stand-in with one
 * deviation through {@see self::near()}, only where nothing matches outright.
 *
 * D-1642: a position of a bill of materials may demand its own rule — and a value — for a key field; {@see self::under()} puts
 * them before the rule of the category, and what then matches fits the position, no stand-in.
 *
 * @see docs/NewConcept/90-decision-log.md D-1540
 */
final class KeyValues
{
    /**
     * @param array<int, list<int>>                                         $keyFields   record → its key fields
     * @param array<int, list<RelationRecord>>                              $rows        record → its rows
     * @param array<int, list<RelationRecord>>                              $partRows    part record → its rows
     * @param array<int, array{factor: string, offset: string, quantity?: int}> $conversions node → its conversion
     */
    public function __construct(
        private readonly array $keyFields,
        private readonly array $rows,
        private readonly array $partRows,
        private readonly array $conversions,
        /** @var array<int, SubstituteRule> key field → its rule (D-1619 F2); a field without one must be the same */
        private readonly array $rules = [],
        /** @var array<int, string> key field → the value a position demands, in the base unit (D-1642) */
        private readonly array $wanted = [],
        /** @var array<int, string> chosen node → its materialised path (D-082), for a choice below another one ({@see self::below()}) */
        private readonly array $paths = [],
    ) {
    }

    /**
     * D-1642: the same comparison under the demands of one position — each demand's rule goes before the category's rule of
     * that field, its value before the guide material's.
     *
     * @param array<int, Demand> $demands key field → demand
     */
    public function under(array $demands): self
    {
        $rules  = $this->rules;
        $wanted = $this->wanted;

        foreach ($demands as $field => $demand) {
            $rules[(int) $field] = $demand->rule;

            if ($demand->value !== null && trim($demand->value) !== '') {
                $wanted[(int) $field] = self::normal($demand->value);
            } else {
                unset($wanted[(int) $field]);
            }
        }

        return new self($this->keyFields, $this->rows, $this->partRows, $this->conversions, $rules, $wanted, $this->paths);
    }

    /**
     * The candidates that carry the record's key — in the order they were asked.
     *
     * @param array<int, list<int>> $candidates record → candidates
     * @return array<int, list<int>> record → matching candidates; a record without match is absent
     */
    public function matching(array $candidates): array
    {
        $out = [];

        foreach ($candidates as $record => $others) {
            if ($this->keyOf((int) $record) === null) {
                continue;
            }

            $alike = array_values(array_filter(array_map('intval', $others), fn (int $other): bool => $this->differing((int) $record, $other) === []));

            if ($alike !== []) {
                $out[(int) $record] = $alike;
            }
        }

        return $out;
    }

    /**
     * D-1642: the key fields of the record — the chips of its demands —, each with the rule of its category and whether it is one
     * quantity (only a quantity can be at least, at most or nearest).
     *
     * @return list<array{field: int, rule: SubstituteRule, quantity: bool}>
     */
    public function keyFieldsOf(int $record): array
    {
        $out = [];

        foreach ($this->keyFields[$record] ?? [] as $field) {
            $out[] = ['field' => (int) $field, 'rule' => $this->rules[(int) $field] ?? SubstituteRule::Equal, 'quantity' => $this->measure($record, (int) $field) !== null];
        }

        return $out;
    }

    /** The record's key, or `null` when its category names no key field. */
    public function keyOf(int $record): ?string
    {
        $fields = $this->compared($record);

        if ($fields === []) {
            return null;
        }

        sort($fields);
        $keys = [];

        foreach ($fields as $field) {
            $values = [];

            foreach ($this->rows[$record] ?? [] as $row) {
                if ($row->relationId === $field) {
                    $values[] = $row->locale . "\x1F" . $this->valueKey($row);
                }
            }

            sort($values);
            $keys[] = $field . "\x1D" . implode("\x1E", $values);
        }

        return implode("\x1C", $keys);
    }

    /** Load time 11.12. (Fertigung Bereitstellung, KeyValues::differing 5768×): what a record says per field, worked out once. */
    private array $memo = [];

    /** @return list<int> */
    private function compared(int $record): array
    {
        return $this->memo['c'][$record] ??= $this->comparedNow($record);
    }

    private function numberless(int $record, int $field): bool
    {
        return $this->memo['n'][$record][$field] ??= $this->numberlessNow($record, $field);
    }

    private function fieldKey(int $record, int $field): string
    {
        return $this->memo['k'][$record][$field] ??= $this->fieldKeyNow($record, $field);
    }

    private function measure(int $record, int $field): ?array
    {
        if (! isset($this->memo['m'][$record]) || ! array_key_exists($field, $this->memo['m'][$record])) {
            $this->memo['m'][$record][$field] = $this->measureNow($record, $field);
        }

        return $this->memo['m'][$record][$field];
    }

    /**
     * D-1619 F2: stand-ins that differ from the record in exactly one key value whose rule is «nearest», the nearest first —
     * offered only for a record nothing matches outright ({@see self::matching()}); the person decides (Stefan 01.12.).
     *
     * D-1718 (Stefan 05.12., box first): with `$choice` — only for the few materials already in a project's box — a stand-in may
     * also differ in one key value that is a choice, not a quantity (a package «THT allgemein» for «radial RM 2 mm»); it comes after
     * the nearest quantities and shows its deviation. A quantity still keeps its rule.
     *
     * @param array<int, list<int>> $candidates record → candidates
     * @return array<int, array<int, int>> record → candidate → the field it differs in, nearest first
     */
    public function near(array $candidates, bool $choice = false): array
    {
        $out = [];

        foreach ($candidates as $record => $others) {
            $record = (int) $record;

            if ($this->keyOf($record) === null) {
                continue;
            }

            $found = [];

            foreach (array_map('intval', $others) as $other) {
                $differ = $this->differing($record, $other);

                if ($differ === []) {
                    continue 2;
                }

                $field = $differ[0];
                $want  = $this->measure($record, $field);
                $have  = $this->measure($other, $field);

                if ($want !== null && isset($this->wanted[$field])) {
                    $want[1] = $this->wanted[$field];
                }

                if (count($differ) !== 1) {
                    continue;
                }

                if ($choice && $want === null && $have === null && ($this->rules[$field] ?? SubstituteRule::Equal) === SubstituteRule::Equal) {
                    $found[] = [$other, $field, INF];

                    continue;
                }

                if (($this->rules[$field] ?? SubstituteRule::Equal) !== SubstituteRule::Nearest || $want === null || $have === null || $want[0] !== $have[0]) {
                    continue;
                }

                $found[] = [$other, $field, self::distance($want[1], $have[1])];
            }

            usort($found, static fn (array $a, array $b): int => $a[2] <=> $b[2]);

            foreach ($found as [$other, $field]) {
                $out[$record][$other] = $field;
            }
        }

        return $out;
    }

    /**
     * The key fields of the record that are compared at all — «any value» leaves its field out (the part number, Stefan 01.12.).
     *
     * @return list<int>
     */
    private function comparedNow(int $record): array
    {
        return array_values(array_filter($this->keyFields[$record] ?? [], fn (int $field): bool => ($this->rules[$field] ?? SubstituteRule::Equal) !== SubstituteRule::Ignore));
    }

    /**
     * The key fields in which the candidate does not stand in for the record under their rules; empty: it does.
     *
     * @return list<int>
     */
    private function differing(int $record, int $other): array
    {
        $differ = [];

        $open = $this->open($record);

        foreach ($this->compared($record) as $field) {
            // D-1718 (Prüftor 05.12.): a quantity known on neither side — no value, or a unit without a number — is not compared.
            if ($this->numberless($record, $field) && $this->numberless($other, $field)) {
                continue;
            }

            // Stefan 28.12. («wieder was Generisches»): a key field the wanted material leaves empty asks for nothing there — a bill
            // naming «Taster 6 × 6 mm · THT» takes the one 8 mm high, a «Buchsenleiste 1×10» without contact kind takes either kind.
            // The empty field is the top of its tree, as «Kinder erfüllen den Vater» (Stefan 20.12.): only downward, a candidate
            // that leaves empty what the material says still differs. A position's demand for the field still counts (D-1642).
            if (isset($open[$field]) && ! isset($this->wanted[$field])) {
                continue;
            }

            $rule = $this->rules[$field] ?? SubstituteRule::Equal;
            $want = $this->measure($record, $field);
            $have = $this->measure($other, $field);

            if ($want !== null && isset($this->wanted[$field])) {
                $want[1] = $this->wanted[$field];
            }

            if (($rule === SubstituteRule::AtLeast || $rule === SubstituteRule::AtMost || isset($this->wanted[$field])) && $want !== null && $have !== null && $want[0] === $have[0]) {
                $compare = self::compare($have[1], $want[1]);

                if (match ($rule) {
                    SubstituteRule::AtLeast => $compare < 0,
                    SubstituteRule::AtMost  => $compare > 0,
                    default                 => $compare !== 0,
                }) {
                    $differ[] = $field;
                }

                continue;
            }

            if ($this->fieldKey($record, $field) !== $this->fieldKey($other, $field) && ! $this->below($other, $record, $field)) {
                $differ[] = $field;
            }
        }

        return $differ;
    }

    /**
     * The key fields the record leaves without any value — but only for a record that names at least one key value: a material
     * saying nothing at all (a bare «Taster» from an import) is no generic one and still asks for the same nothing.
     *
     * @return array<int, true>
     */
    private function open(int $record): array
    {
        if (isset($this->memo['o'][$record])) {
            return $this->memo['o'][$record];
        }

        $said = [];

        foreach ($this->rows[$record] ?? [] as $row) {
            $said[$row->relationId] = true;
        }

        $open = [];

        foreach ($this->compared($record) as $field) {
            if (! isset($said[$field])) {
                $open[$field] = true;
            }
        }

        return $this->memo['o'][$record] = count($open) < count($this->compared($record)) ? $open : [];
    }

    /**
     * Stefan 20.12. (card «Ja, Kinder erfüllen den Vater»): a choice below the record's one fulfils it — a bill asking «THT» takes
     * a material «radial RM 2,5 mm», as a list filter does (D-1477, {@see \Taxmod\Core\Listing\ChoiceFilter}). Only downward:
     * a material that says no more than «THT» does not fulfil «radial RM 2,5 mm», its pitch is unknown.
     */
    private function below(int $other, int $record, int $field): bool
    {
        $want = $this->choiceOf($record, $field);
        $have = $this->choiceOf($other, $field);

        if ($want === null || $have === null) {
            return false;
        }

        $top  = $this->paths[$want] ?? '';
        $path = $this->paths[$have] ?? '';

        return $top !== '' && str_starts_with($path, $top . '.');
    }

    /** The one node a record chose in a field; null for none, several or a value that is no node. */
    private function choiceOf(int $record, int $field): ?int
    {
        $rows = array_values(array_filter($this->rows[$record] ?? [], static fn (RelationRecord $row): bool => $row->relationId === $field));

        return count($rows) === 1 && $rows[0]->value->reference !== null && $rows[0]->value->referenceSpace === ReferenceSpace::Node ? $rows[0]->value->reference : null;
    }

    /**
     * D-1718: the record says no number for this field — it holds no value, or its one value is a part without a number (a unit
     * alone). A choice (a package) is never numberless: it names a node.
     */
    private function numberlessNow(int $record, int $field): bool
    {
        $rows = array_values(array_filter($this->rows[$record] ?? [], static fn (RelationRecord $row): bool => $row->relationId === $field));

        if ($rows === []) {
            return true;
        }

        if (count($rows) !== 1 || $rows[0]->value->reference === null || $rows[0]->value->referenceSpace !== ReferenceSpace::Record) {
            return false;
        }

        foreach ($this->partRows[$rows[0]->value->reference] ?? [] as $row) {
            if ($row->value->decimal !== null) {
                return false;
            }
        }

        return true;
    }

    private function fieldKeyNow(int $record, int $field): string
    {
        $values = [];

        foreach ($this->rows[$record] ?? [] as $row) {
            if ($row->relationId === $field) {
                $values[] = $row->locale . "\x1F" . $this->valueKey($row);
            }
        }

        sort($values);

        return implode("\x1E", $values);
    }

    /**
     * A key value that is one quantity: what else it says (its unit without a conversion) and its number in the base unit.
     *
     * @return array{0: string, 1: string}|null
     */
    private function measureNow(int $record, int $field): ?array
    {
        $rows = array_values(array_filter($this->rows[$record] ?? [], static fn (RelationRecord $row): bool => $row->relationId === $field));
        $part = count($rows) === 1 && $rows[0]->value->reference !== null && $rows[0]->value->referenceSpace === ReferenceSpace::Record
            ? ($this->partRows[$rows[0]->value->reference] ?? null) : null;

        if ($part === null) {
            return null;
        }

        $numbers = array_values(array_filter($part, static fn (RelationRecord $row): bool => $row->value->decimal !== null));

        if (count($numbers) !== 1) {
            return null;
        }

        $rest   = [];
        $number = '';

        foreach (explode("\x1C", $this->partKey($part)) as $piece) {
            $at = strpos($piece, "\x1D" . 'number:');

            if ($at === false) {
                $rest[] = $piece;
            } else {
                $number = substr($piece, $at + strlen("\x1D" . 'number:'));
            }
        }

        return $number === '' ? null : [implode("\x1C", $rest), $number];
    }

    /** -1, 0 or 1 as `$a` is below, equal to or above `$b`. */
    private static function compare(string $a, string $b): int
    {
        return self::normal($a) === self::normal($b) ? 0 : ((float) $a <=> (float) $b);
    }

    /** How far apart two quantities lie, by ratio where both are positive (200 mA is nearer 250 mA than 500 mA). */
    private static function distance(string $a, string $b): float
    {
        $x = (float) $a;
        $y = (float) $b;

        return $x > 0 && $y > 0 ? abs(log($y / $x)) : abs($y - $x);
    }

    private function valueKey(RelationRecord $row): string
    {
        $value = $row->value;

        if ($value->reference !== null && $value->referenceSpace === ReferenceSpace::Record && isset($this->partRows[$value->reference])) {
            return 'part:' . $this->partKey($this->partRows[$value->reference]);
        }

        return json_encode($value->rawValue()) ?: '';
    }

    /** @param list<RelationRecord> $rows */
    private function partKey(array $rows): string
    {
        $numbers = array_values(array_filter($rows, static fn (RelationRecord $row): bool => $row->value->decimal !== null));

        // Only a part with one number is a quantity to fold; anything else compares as stored.
        if (count($numbers) !== 1) {
            return self::plain($rows);
        }

        $others = [];

        foreach ($rows as $row) {
            $value = $row->value;

            if ($row === $numbers[0] || ($value->reference !== null && $value->referenceSpace === ReferenceSpace::Node && isset($this->conversions[$value->reference]))) {
                continue;
            }

            $others[] = $row->relationId . "\x1D" . $row->locale . "\x1D" . json_encode($value->rawValue());
        }

        $folded = Amounts::conversionsOf($rows, $this->conversions);
        $number = Amounts::folded((string) $numbers[0]->value->decimal, $folded);

        // D-1770: a unit folded into its reference unit leaves the key, its quantity stays — 8 Bit and 1 Byte meet, 1 Byte and 1 m do not.
        foreach ($folded as $conversion) {
            if (isset($conversion['quantity'])) {
                $others[] = 'quantity' . "\x1D" . $conversion['quantity'];
            }
        }

        $others[] = $numbers[0]->relationId . "\x1D" . 'number:' . self::normal($number);
        sort($others);

        return implode("\x1C", $others);
    }

    /** @param list<RelationRecord> $rows */
    private static function plain(array $rows): string
    {
        $keys = array_map(static fn (RelationRecord $row): string => $row->relationId . "\x1D" . $row->locale . "\x1D" . json_encode($row->value->rawValue()), $rows);
        sort($keys);

        return implode("\x1C", $keys);
    }

    /** @return array{0: bool, 1: string, 2: int} negative, digits, places after the point */
    private static function parts(string $decimal): array
    {
        $decimal  = trim($decimal);
        $negative = str_starts_with($decimal, '-');
        $decimal  = ltrim($decimal, '+-');
        [$whole, $fraction] = array_pad(explode('.', $decimal, 2), 2, '');

        return [$negative, ltrim($whole . $fraction, '0') ?: '0', strlen($fraction)];
    }

    private static function compose(bool $negative, string $digits, int $places): string
    {
        $digits = str_pad($digits, $places + 1, '0', STR_PAD_LEFT);
        $whole  = ltrim(substr($digits, 0, strlen($digits) - $places), '0') ?: '0';
        $text   = $places === 0 ? $whole : $whole . '.' . substr($digits, -$places);

        return self::normal(($negative ? '-' : '') . $text);
    }

    /** Without trailing zeros after the point and without «-0». */
    public static function normal(string $decimal): string
    {
        [$negative, $digits, $places] = self::parts($decimal);
        $digits = str_pad($digits, $places + 1, '0', STR_PAD_LEFT);
        $whole  = ltrim(substr($digits, 0, strlen($digits) - $places), '0') ?: '0';
        $part   = rtrim($places === 0 ? '' : substr($digits, -$places), '0');
        $text   = $part === '' ? $whole : $whole . '.' . $part;

        return $negative && $text !== '0' ? '-' . $text : $text;
    }

    public static function multiply(string $a, string $b): string
    {
        [$negA, $digitsA, $placesA] = self::parts($a);
        [$negB, $digitsB, $placesB] = self::parts($b);
        $product = array_fill(0, strlen($digitsA) + strlen($digitsB), 0);

        for ($i = strlen($digitsA) - 1; $i >= 0; $i--) {
            for ($j = strlen($digitsB) - 1; $j >= 0; $j--) {
                $product[$i + $j + 1] += (int) $digitsA[$i] * (int) $digitsB[$j];
            }
        }

        for ($k = count($product) - 1; $k > 0; $k--) {
            $product[$k - 1] += intdiv($product[$k], 10);
            $product[$k] %= 10;
        }

        return self::compose($negA !== $negB, ltrim(implode('', $product), '0') ?: '0', $placesA + $placesB);
    }

    public static function add(string $a, string $b): string
    {
        [$negA, $digitsA, $placesA] = self::parts($a);
        [$negB, $digitsB, $placesB] = self::parts($b);
        $places  = max($placesA, $placesB);
        $digitsA = $digitsA . str_repeat('0', $places - $placesA);
        $digitsB = $digitsB . str_repeat('0', $places - $placesB);
        $length  = max(strlen($digitsA), strlen($digitsB));
        $digitsA = str_pad($digitsA, $length, '0', STR_PAD_LEFT);
        $digitsB = str_pad($digitsB, $length, '0', STR_PAD_LEFT);

        if ($negA === $negB) {
            return self::compose($negA, self::sum($digitsA, $digitsB), $places);
        }

        $order = strcmp($digitsA, $digitsB);

        if ($order === 0) {
            return '0';
        }

        return $order > 0
            ? self::compose($negA, self::difference($digitsA, $digitsB), $places)
            : self::compose($negB, self::difference($digitsB, $digitsA), $places);
    }

    private static function sum(string $a, string $b): string
    {
        $out   = '';
        $carry = 0;

        for ($i = strlen($a) - 1; $i >= 0; $i--) {
            $digit = (int) $a[$i] + (int) $b[$i] + $carry;
            $out   = ($digit % 10) . $out;
            $carry = intdiv($digit, 10);
        }

        return ltrim(($carry > 0 ? (string) $carry : '') . $out, '0') ?: '0';
    }

    /** `$a - $b` for `$a ≥ $b`, both of one length. */
    private static function difference(string $a, string $b): string
    {
        $out    = '';
        $borrow = 0;

        for ($i = strlen($a) - 1; $i >= 0; $i--) {
            $digit  = (int) $a[$i] - (int) $b[$i] - $borrow;
            $borrow = $digit < 0 ? 1 : 0;
            $out    = ($digit + 10 * $borrow) . $out;
        }

        return ltrim($out, '0') ?: '0';
    }
}
