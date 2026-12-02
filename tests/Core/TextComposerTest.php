<?php declare(strict_types=1);

namespace Taxmod\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Taxmod\Core\Service\TextComposer;

/**
 * Ein Rechenfeld bildet Text: Vorlage aus Schritten plus Zuordnung ([D-1641](../../docs/NewConcept/90-decision-log.md)).
 *
 * @see docs/NewConcept/90-decision-log.md D-1641
 */
final class TextComposerTest extends TestCase
{
    /** Die Kurzform eines Schalters, nur aus Schritten — keine Zeile im Kode kennt Pole oder Stellungen. */
    private const KURZFORM = [
        ['field' => 11, 'mapping' => '', 'text' => 'P'],
        ['field' => 12, 'mapping' => '', 'text' => 'T'],
        ['field' => null, 'mapping' => "1P1T=SPST; 1P2T=SPDT;\n2P1T=DPST; 2P2T=DPDT", 'text' => ''],
    ];

    /** @param array<int, string> $werte */
    private static function bilde(array $schritte, array $werte): ?string
    {
        return TextComposer::compose($schritte, static fn (int $feld): ?string => $werte[$feld] ?? null);
    }

    #[Test]
    public function the_mapping_names_the_known_forms_and_leaves_the_rest_as_the_template_gives_it(): void
    {
        self::assertSame('SPST', self::bilde(self::KURZFORM, [11 => '1', 12 => '1']));
        self::assertSame('SPDT', self::bilde(self::KURZFORM, [11 => '1', 12 => '2']));
        self::assertSame('DPDT', self::bilde(self::KURZFORM, [11 => '2', 12 => '2']));
        self::assertSame('2P3T', self::bilde(self::KURZFORM, [11 => '2', 12 => '3']));
        self::assertSame('4P2T', self::bilde(self::KURZFORM, [11 => '4', 12 => '2']));
    }

    #[Test]
    public function a_mapping_at_a_field_maps_its_value(): void
    {
        $schritte = [['field' => 7, 'mapping' => '1=S; 2=D', 'text' => 'P']];

        self::assertSame('DP', self::bilde($schritte, [7 => '2']));
        self::assertSame('3P', self::bilde($schritte, [7 => '3']));
    }

    #[Test]
    public function an_empty_field_leaves_the_text_empty_never_half_built(): void
    {
        self::assertNull(self::bilde(self::KURZFORM, [11 => '2']));
        self::assertNull(self::bilde(self::KURZFORM, [11 => '', 12 => '2']));
        self::assertNull(self::bilde([], [11 => '2']));
    }

    #[Test]
    public function the_mapping_reads_entries_split_by_semicolon_or_line_and_trims_them(): void
    {
        self::assertSame(['1' => 'S', '2' => 'D', 'a b' => 'x=y'], TextComposer::mapping(" 1 = S ;\r\n2=D;; a b =x=y; ohne"));
    }

    /**
     * ⚠️ *Wächter «keine Sonderlogik je Knoten, Name oder Feld» (D-1641, Prüftor-Auflage): der Textschritt, sein Bildner und sein Aufruf
     * im Renderer nennen keine Nummer eines Knotens oder Feldes und kein Wort eines Anwenders.*
     */
    #[Test]
    public function no_node_field_or_name_is_special_cased(): void
    {
        $wurzel = dirname(__DIR__, 2);
        $quellen = [
            file_get_contents($wurzel . '/src/Core/Addon/TextStep.php'),
            file_get_contents($wurzel . '/src/Core/Service/TextComposer.php'),
        ];
        $rendering = (string) file_get_contents($wurzel . '/src/Core/Service/Rendering.php');
        $anfang    = strpos($rendering, 'private function gebildeteTexte(');
        self::assertNotFalse($anfang);
        $quellen[] = "<?php " . substr($rendering, $anfang, (int) strpos($rendering, 'private function pathValueFor(', $anfang) - $anfang);

        foreach ($quellen as $quelle) {
            $code = '';

            foreach (token_get_all((string) $quelle) as $token) {
                if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }

                $code .= is_array($token) ? $token[1] : $token;
            }

            self::assertDoesNotMatchRegularExpression('/\b\d{4,}\b/', $code, 'keine Knoten- oder Feldnummer');
            self::assertDoesNotMatchRegularExpression('/Pole|Stellung|Schalter|SPDT|DPDT/i', $code, 'kein Wort eines Anwenders');
        }
    }
}
