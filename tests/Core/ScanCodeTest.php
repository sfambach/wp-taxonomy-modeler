<?php declare(strict_types=1);

namespace Taxmod\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Taxmod\Core\Description\ValueInput;
use Taxmod\Core\Model\Node;
use Taxmod\Core\Model\NodeClass\Contracts;
use Taxmod\Core\Model\ResolvedSetting;
use Taxmod\Core\Model\SimpleType;
use Taxmod\Core\Model\Type\TextType;
use Taxmod\Core\Model\TypedValue;
use Taxmod\Core\Renderer\FieldRenderer;
use Taxmod\Core\Renderer\Level;
use Taxmod\Core\Renderer\Purpose;
use Taxmod\Core\Renderer\RenderContext;
use Taxmod\Core\Renderer\ScanCode;

/** «Scannbar» at the data element (Stefan 2026-12-18): the text type declares it, the field input carries it to the camera button. */
final class ScanCodeTest extends TestCase
{
    #[Test]
    public function the_text_type_declares_scan_and_it_is_off_unless_said(): void
    {
        $declared = Contracts::of(TextType::class)->attribute(ScanCode::KEY);

        self::assertNotNull($declared, 'a data element of type text can be made scannable');
        self::assertSame(ScanCode::Off, (new TextType())->scan);
    }

    #[Test]
    public function a_field_input_carries_the_scan_kind_of_its_setting(): void
    {
        foreach ([ScanCode::Label, ScanCode::Gtin, ScanCode::Text] as $code) {
            self::assertSame($code->value, $this->input([ScanCode::KEY => TypedValue::ofText($code->value)])->scan, $code->value);
        }
    }

    #[Test]
    public function off_silence_and_a_typo_draw_no_camera(): void
    {
        self::assertSame('', $this->input([])->scan);
        self::assertSame('', $this->input([ScanCode::KEY => TypedValue::ofText('off')])->scan);
        self::assertSame('', $this->input([ScanCode::KEY => TypedValue::ofText('qr')])->scan);
    }

    #[Test]
    public function reading_a_field_shows_no_camera(): void
    {
        $context = $this->context(Purpose::Display, [ScanCode::KEY => TypedValue::ofText('gtin')]);

        self::assertNotInstanceOf(ValueInput::class, (new FieldRenderer())->render(Node::create(7, 'x', null), $context)->piece());
    }

    /** @param array<string, TypedValue> $settings */
    private function input(array $settings): ValueInput
    {
        $piece = (new FieldRenderer())->render(Node::create(7, 'x', null), $this->context(Purpose::Edit, $settings))->piece();
        self::assertInstanceOf(ValueInput::class, $piece);

        return $piece;
    }

    /** @param array<string, TypedValue> $settings */
    private function context(Purpose $purpose, array $settings): RenderContext
    {
        $resolved = [];

        foreach ($settings as $key => $one) {
            $resolved[$key] = new ResolvedSetting($key, $one, 1, true);
        }

        return new RenderContext($purpose, TypedValue::ofText('4006381333931'), $resolved, '', Level::Admin, true, 'v[7]', SimpleType::Text);
    }
}
