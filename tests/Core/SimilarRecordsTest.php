<?php declare(strict_types=1);

namespace Taxmod\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Taxmod\Core\Service\SimilarRecords;

final class SimilarRecordsTest extends TestCase
{
    private const PART = 10;

    private const ARTICLE = 11;

    private const NAME = 12;

    private const FIRST = 20;

    private const LAST = 21;

    /** @return array<int, array<int, list<string>>> */
    private static function records(): array
    {
        return [
            101 => [self::PART => ['LM317T'], self::ARTICLE => ['511-LM317T'], self::NAME => ['Spannungsregler LM317 TO-220']],
            102 => [self::PART => ['NE555P'], self::NAME => ['Timer NE555 DIP-8']],
            103 => [self::ARTICLE => ['C 123/45.6'], self::NAME => ['Widerstand 10k 0805']],
            104 => [self::NAME => ['Größenlehre Stahl']],
            105 => [self::PART => ['1'], self::NAME => ['Kabelbinder']],
        ];
    }

    #[Test]
    public function an_identifier_key_drops_case_spaces_dashes_dots_slashes_and_noise_at_the_ends(): void
    {
        self::assertSame('lm317t', SimilarRecords::identifierKey(' lm-317 T. '));
        self::assertSame('c123456', SimilarRecords::identifierKey('C 123/45.6'));
        self::assertSame('ab12', SimilarRecords::identifierKey('#AB_12;'));
        self::assertSame('a1b2', SimilarRecords::identifierKey("A1\u{2013}B2"));
    }

    #[Test]
    public function a_name_key_folds_case_marks_and_signs_and_sorts_the_words(): void
    {
        self::assertSame('hans mueller peter', SimilarRecords::nameKey('Müller, Hans-Peter'));
        self::assertSame(SimilarRecords::nameKey('Hans Peter Müller'), SimilarRecords::nameKey('MUELLER,  hans   peter.'));
        self::assertSame('cafe obrien', SimilarRecords::nameKey("Café O'Brien"));
    }

    #[Test]
    public function the_same_identifier_is_found_whatever_its_spelling(): void
    {
        $found = (new SimilarRecords())->among([self::PART => ['lm 317-t']], [self::PART, self::ARTICLE], [self::NAME], self::records());

        self::assertSame(101, $found[0]['record']);
        self::assertSame(SimilarRecords::REASON_IDENTIFIER, $found[0]['reason']);
        self::assertSame(1.0, $found[0]['score']);
        self::assertSame(self::PART, $found[0]['field']);
        self::assertSame('LM317T', $found[0]['value']);
        self::assertSame('Spannungsregler LM317 TO-220', $found[0]['title']);
    }

    #[Test]
    public function identifier_fields_are_one_pool(): void
    {
        // *A number typed into the other identifier field still names the same record.*
        $found = (new SimilarRecords())->among([self::PART => ['c123-456']], [self::PART, self::ARTICLE], [], self::records());

        self::assertSame([103], array_column($found, 'record'));
        self::assertSame(self::ARTICLE, $found[0]['field']);
    }

    #[Test]
    public function a_field_not_named_as_identifier_is_not_compared(): void
    {
        $found = (new SimilarRecords())->among([self::PART => ['C123456']], [self::PART], [], self::records());

        self::assertSame([], $found);
    }

    #[Test]
    public function a_too_short_identifier_is_not_compared(): void
    {
        $found = (new SimilarRecords())->among([self::PART => ['1']], [self::PART], [], self::records());

        self::assertSame([], $found);
    }

    #[Test]
    public function a_similar_name_is_found_with_its_score(): void
    {
        $found = (new SimilarRecords())->among([self::NAME => ['Groessenlehre, Stahl']], [self::PART], [self::NAME], self::records());

        self::assertSame(104, $found[0]['record']);
        self::assertSame(SimilarRecords::REASON_NAME, $found[0]['reason']);
        self::assertSame(1.0, $found[0]['score']);

        $typo = (new SimilarRecords())->among([self::NAME => ['Tmer NE555 DIP-8']], [], [self::NAME], self::records());

        self::assertSame(102, $typo[0]['record']);
        self::assertGreaterThanOrEqual(SimilarRecords::NAME_THRESHOLD, $typo[0]['score']);
        self::assertLessThan(1.0, $typo[0]['score']);

        // *«DIP-8» and «DIP8» are one name: the words are compared in their order too, run together.*
        $joined = (new SimilarRecords())->among([self::NAME => ['Timer NE555 DIP8']], [], [self::NAME], self::records());

        self::assertSame([102], array_column($joined, 'record'));
        self::assertSame(1.0, $joined[0]['score']);
    }

    #[Test]
    public function an_unlike_name_is_not_found_and_the_threshold_is_the_callers(): void
    {
        $rule = new SimilarRecords();

        self::assertSame([], $rule->among([self::NAME => ['Kondensator 100nF']], [], [self::NAME], self::records()));
        self::assertSame([], $rule->among([self::NAME => ['Tmer NE555 DIP-8']], [], [self::NAME], self::records(), 1.0));
    }

    #[Test]
    public function several_name_fields_make_one_name_in_any_order(): void
    {
        $contacts = [7 => [self::FIRST => ['Hans-Peter'], self::LAST => ['Müller']], 8 => [self::FIRST => ['Anna'], self::LAST => ['Schmidt']]];
        $found    = (new SimilarRecords())->among([self::FIRST => ['Mueller'], self::LAST => ['Hans Peter']], [], [self::FIRST, self::LAST], $contacts);

        self::assertSame([7], array_column($found, 'record'));
        self::assertSame(1.0, $found[0]['score']);
        self::assertSame('Hans-Peter Müller', $found[0]['title']);
    }

    #[Test]
    public function identifier_matches_come_first_and_a_record_stands_once(): void
    {
        $found = (new SimilarRecords())->among(
            [self::PART => ['NE555P'], self::NAME => ['Spannungsregler LM317 TO220']],
            [self::PART],
            [self::NAME],
            self::records()
        );

        self::assertSame([102, 101], array_column($found, 'record'));
        self::assertSame([SimilarRecords::REASON_IDENTIFIER, SimilarRecords::REASON_NAME], array_column($found, 'reason'));
    }

    #[Test]
    public function a_record_without_name_is_titled_by_its_identifier_and_the_limit_holds(): void
    {
        $records = [1 => [self::PART => ['ABC-1']], 2 => [self::PART => ['abc1']], 3 => [self::PART => ['ABC.1']]];
        $found   = (new SimilarRecords())->among([self::PART => ['abc 1']], [self::PART], [self::NAME], $records, SimilarRecords::NAME_THRESHOLD, 2);

        self::assertSame([1, 2], array_column($found, 'record'));
        self::assertSame('ABC-1', $found[0]['title']);
    }

    #[Test]
    public function nothing_asked_finds_nothing(): void
    {
        self::assertSame([], (new SimilarRecords())->among([], [self::PART], [self::NAME], self::records()));
    }
}
