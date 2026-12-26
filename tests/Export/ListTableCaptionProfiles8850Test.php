<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Export\PlainTextExporter;
use MarkupCarve\Carve\Extension\ListTable;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The degraded form of a list table is the same with and without its extension (markup-carve/carve#8850).
 */
final class ListTableCaptionProfiles8850Test extends TestCase
{
    /**
     * @var string
     */
    private const TAIL = "\n[ref]: /r\n\n[^n]: note\n";

    /**
     * @return array<string, array{string, string}>
     */
    public static function documents(): array
    {
        return [
            'text and a label' => [self::table(' "C" [Set]'), 'C - - a - b'],
            'a link' => [self::table(' "C [c][ref]" [Set]'), 'C c - - a - b'],
            'an image' => [self::table(' "C ![alt][ref]"'), 'C [img: alt] - - a - b'],
            'a note' => [self::table(' "C[^n]"'), 'C - - a - b'],
            'a cross-reference' => [self::table(' "C </#H>"') . "\n= H\n", "C H - - a - b\n\n# H"],
            'a symbol' => [self::table(' "C :a:"'), 'C :a: - - a - b'],
            'no caption' => [self::table(''), '- - a - b'],
            'a table in a list' => [
                "- x\n\n" . (string)preg_replace('/^/m', '  ', self::table(' "C [c][ref]"')) . "\n",
                "- x\n\n  C c - - a - b",
            ],
            'a table in a degraded block' => [":::: note \"N\"\n" . self::table(' "C [c][ref]"') . "::::\n", 'N C c - - a - b'],
        ];
    }

    #[DataProvider('documents')]
    public function testTheCaptionStaysInTheDegradedForm(string $block, string $plain): void
    {
        $source = $block . self::TAIL;
        foreach ([RenderProfile::Comment, RenderProfile::Minimal] as $profile) {
            $options = new Options(profile: $profile);
            $core = Carve::parse($source);
            $claimed = Carve::parse($source, new Options(extensions: [ListTable::bundle()]));
            self::assertSame($plain . "\n", Carve::writeTo('plain', $claimed, $options));
            foreach (['plain', 'ansi', 'markdown'] as $target) {
                self::assertSame(Carve::writeTo($target, $core, $options), Carve::writeTo($target, $claimed, $options), $target);
            }
            $html = Carve::render($source, $options);
            foreach ([ListTable::bundle(), ListTable::bundle()->withoutRenderers()] as $bundle) {
                $extended = new Options(profile: $profile, extensions: [$bundle]);
                self::assertSame($html, Carve::render($source, $extended));
                self::assertSame($html, Carve::render(Carve::decodeTree(Carve::encodeTree($claimed)), $extended));
            }
        }
    }

    public function testTheBlockIsReportedOnce(): void
    {
        $tree = Carve::parse(self::table(' "C [c](/u) ![i](/i)"'), new Options(extensions: [ListTable::bundle()]));
        $result = (new PlainTextExporter())->export($tree, new Options(profile: RenderProfile::Minimal));

        self::assertSame(
            ['Degraded a construct the profile "minimal" does not allow: block_extension.'],
            array_map(static fn (Diagnostic $one): string => $one->message, $result->diagnostics),
        );
    }

    public function testACoreTitleAndCaptionKeepWhatHasNoPlainText(): void
    {
        $source = "::: note \"N ![a](/i) </#H> :s:\"\nx\n:::\n\n> q\n^ C ![a](/i) </#H>\n\n= H\n";
        $output = Carve::writeTo('plain', Carve::parse($source), new Options(profile: RenderProfile::Minimal));

        self::assertSame("N [img: a] H :s: x\n\n> q\n\nC [img: a] H\n\n# H\n", $output);
    }

    private static function table(string $caption): string
    {
        return "::: list-table{$caption}\n- - [a][ref]\n  - b\n:::\n";
    }
}
