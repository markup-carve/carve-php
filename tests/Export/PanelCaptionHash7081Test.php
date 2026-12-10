<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

/**
 * carve#7081: Markdown export escapes a caption's `#` only where it would open an ATX heading (CARVE-P11-025).
 *
 * Ports 0.1.14 carve-rs tests/a_panel_caption_number_stays_literal.rs, the_non_html_targets_agree.
 */
final class PanelCaptionHash7081Test extends TestCase
{
    /**
     * @var list<string>
     */
    private const HOSTS = ['![one](a.png)', "```\nc\n```", '> q', '| a |'];

    public function testWritesTheReleased01Output(): void
    {
        self::assertSame(
            "![one](a.png)\n\n*Panel #: One*\n\n**Figure 1: Group**\n",
            Carve::writeTo('markdown', Carve::parse(self::group('![one](a.png)', 'Panel #: One'))),
        );
    }

    public function testEscapesTheHashOnlyWhereItWouldOpenAHeading(): void
    {
        $checked = 0;
        foreach (self::HOSTS as $host) {
            foreach (['', 'Panel ', 'A ', 'x: ', '(', '*b* ', '`c` '] as $lead) {
                foreach (['', ': One', ' One', ':', ' #', '.', "\tx", ' # y'] as $trail) {
                    foreach ([self::group($host, $lead . '#' . $trail), $host . "\n^ " . $lead . '#' . $trail . "\n"] as $source) {
                        $output = Carve::writeTo('markdown', Carve::parse($source));
                        foreach (explode("\n", $output) as $line) {
                            if (str_contains($line, '\\#')) {
                                self::assertMatchesRegularExpression('/^\\\\#(?:[ \t]|$)/', $line, $source);
                            }
                        }
                        $back = Carve::parse(Carve::importDocument($output, ...Opts::import(['from' => 'gfm']))->source);
                        $kinds = array_map(static fn ($n): string => $n->type()->value, $back->children);
                        self::assertNotContains('heading', $kinds, $source);
                        $checked++;
                    }
                }
            }
        }
        self::assertSame(448, $checked);
    }

    public function testAFlattenedCaptionNeverStartsAnotherBlock(): void
    {
        $checked = 0;
        foreach (['#', '# x', '## y', '- x', '+ x', '> x', '1. x', '***'] as $starter) {
            for ($pad = 0; $pad < 36; $pad++) {
                $output = Carve::writeTo('markdown', Carve::parse(self::group('| a |', $starter . str_repeat(' z', $pad))));
                $back = Carve::parse(Carve::importDocument($output, ...Opts::import(['from' => 'gfm']))->source);
                $types = array_map(static fn ($n): string => $n->type()->value, $back->children);
                self::assertSame(['table', 'paragraph', 'paragraph'], $types, $starter);
                $checked++;
            }
        }
        self::assertSame(288, $checked);
    }

    private static function group(string $host, string $caption): string
    {
        return "::: figure\n" . $host . "\n^ " . $caption . "\n:::\n^ Figure #: Group\n";
    }
}
