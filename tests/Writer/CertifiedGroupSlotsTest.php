<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Writer\TextWriteContext;
use MarkupCarve\Carve\Writer\WriteSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088: a group that skips its pass is written as its pass writes it. Each risky inline and each escaped block
 * opener stands in each container and slot, and `WriteSession::$certifiesGroups` turns the skipping off to compare.
 */
final class CertifiedGroupSlotsTest extends TestCase
{
    /**
     * @var string
     */
    private const RISKY = "*a*: [x](u)\n";

    /**
     * @var list<string>
     */
    private const INLINES = [
        '*/a */*', '/a *b /*/', '*x**"*', '_*a_ b*_', '{ [a](u)', '*[t *](u)*', "it\\'s \\\"q\\\" \\...", '`^` ^ x', '`\\{` \\{#x}',
        '</b/', 'Use \\*star* here', '<a> <b x', '::: \\"x\\"', '[a]: u \\"t\\"',
    ];

    /**
     * @var list<string>
     */
    private const OPENERS = [
        '::: note', '# x', '> x', '- x', '* x', '1. x', 'iv. x', '| a |', '---', '```',
        '%% x', '{#x}', '[a]: u', '[^n]: t', '*[L]: H',
        ': d', '= T', '^ c',
    ];

    /**
     * @return array<string, array{string, string, string}> What stands before the content, before each later line and
     *   behind it.
     */
    public static function containers(): array
    {
        return [
            'paragraph' => ['', '', ''],
            'later line' => ["w\n", '', ''],
            'bullet' => ['- ', '  ', ''],
            'ordered item' => ['1. ', '   ', ''],
            'roman item' => ['iv. ', '    ', ''],
            'task' => ['- [ ] ', '  ', ''],
            'second block of an item' => ["- w\n\n  ", '  ', ''],
            'nested item' => ["- w\n  - ", '    ', ''],
            'quote' => ['> ', '> ', ''],
            'item in a quote' => ['> - ', '>   ', ''],
            'quote in an item' => ['- > ', '  > ', ''],
            'definition' => [":: t\n:  ", '   ', ''],
            'div' => ["::: box\n", '', "\n:::"],
            'admonition' => ["::: note\n", '', "\n:::"],
            'line block' => ['| ', '| ', ''],
            'footnote' => ["a[^n]\n\n[^n]: ", '  ', ''],
            'header' => ["::: header\n", '', "\n:::"],
            'footer' => ["::: footer\n", '', "\n:::"],
            'figure' => ["::: figure\n", '', "\n^ c\n:::"],
        ];
    }

    /**
     * @return array<string, array{string, string}> What stands before and behind the content, which is one line.
     */
    public static function slots(): array
    {
        return [
            'heading' => ['= ', ''],
            'term' => [':: ', "\n:  d"],
            'admonition title' => ['::: note "', "\"\na\n:::"],
            'div title' => ['::: box "', "\"\na\n:::"],
            'code title' => ['``` js "', "\"\na\n```"],
            'image caption' => ["![a](u)\n^ ", ''],
            'quote caption' => ["> q\n^ ", ''],
            'table caption' => ["|= a |\n| b |\n^ ", ''],
            'code caption' => ["```\na\n```\n^ ", ''],
            'figure caption' => ["::: figure\n![a](u)\n\n![b](u)\n:::\n^ ", ''],
            'cell' => ['| ', ' | b |'],
            'header cell' => ['|= ', " |= b |\n| c | d |"],
            'inline footnote' => ['a^[', '] b'],
            'link' => ['a [', '](u) b'],
            'image' => ['a ![', '](u) b'],
            'span' => ['a [', ']{.c} b'],
            'citation' => ['a [see ', ' @k] b'],
            'strong' => ['*w ', ' w*'],
        ];
    }

    #[DataProvider('containers')]
    public function testAContainer(string $before, string $later, string $behind): void
    {
        $contents = self::INLINES;
        foreach (self::OPENERS as $opener) {
            $contents[] = "\\{$opener}\n# x";
        }
        $this->assertCertified(array_map(
            static fn (string $content): string => $before . str_replace("\n", "\n" . $later, $content) . $behind . "\n",
            $contents,
        ));
    }

    #[DataProvider('slots')]
    public function testASlot(string $before, string $behind): void
    {
        $openers = array_map(static fn (string $opener): string => '\\' . $opener, self::OPENERS);
        $this->assertCertified(array_map(
            static fn (string $content): string => $before . $content . $behind . "\n",
            [...self::INLINES, ...$openers],
        ));
    }

    /**
     * @return array<string, array{string, string, string, string}> What stands before the inline, behind it, before each
     *   later line of the opener and behind that.
     */
    public static function slotPairs(): array
    {
        return [
            'title and body' => ['::: note "', "\"\n", '', "\n:::"],
            'title and item' => ['::: box "', "\"\n- ", '  ', "\n:::"],
            'term and description' => [':: ', "\n:  ", '   ', ''],
            'header cell and cell' => ['|= ', " |= b |\n| ", '', ' | c |'],
            'two blocks of a body' => ["::: note\n", "\n\n", '', "\n:::"],
            'two blocks of an item' => ['- ', "\n\n  ", '  ', ''],
        ];
    }

    #[DataProvider('slotPairs')]
    public function testAnInlineAndAnOpenerInOneGroup(string $before, string $between, string $later, string $behind): void
    {
        foreach (['*a*: *b*', '*/a */*', '*a*: [x](u)', '*x**"*', '{ [a](u)'] as $inline) {
            foreach (self::OPENERS as $opener) {
                $lines = $behind === ' | c |' ? "\\{$opener}" : "\\{$opener}\n{$later}# x";
                $this->assertCertifiedDocuments($before . $inline . $between . $lines . $behind . "\n");
            }
        }
    }

    #[DataProvider('captioned')]
    public function testACaptionAndAnOpenerInOneGroup(string $before, string $later, string $behind): void
    {
        foreach (['*a*: *b*', '*/a */*', '*a*: [x](u)'] as $inline) {
            foreach (self::OPENERS as $opener) {
                $lines = $later === '' ? "\\{$opener}" : "\\{$opener}\n{$later}# x";
                $this->assertCertifiedDocuments($before . $lines . $behind . "\n^ " . $inline . "\n");
            }
        }
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function captioned(): array
    {
        return ['quote' => ['> ', '> ', ''], 'table' => ["|= a |\n| ", '', ' |']];
    }

    public function testATitleLeavesTheEscapesOfItsBodyToTheRounds(): void
    {
        $source = "::: note \"*a*: *b*\"\n\\::: note\n# x\n:::\n";
        $written = "::: note \"*a*: *b*\"\n\\::: note\n\\# x\n:::\n";

        self::assertSame($written, $this->format($source, true));
        self::assertSame($written . "\nx\n", $this->format($source . "\nx\n", true));
    }

    public function testAnAbbreviationLineTakesNoEscapeBesideARisk(): void
    {
        $groups = [
            "::: note \"*a*: *b*\"\n%s*[L]: H\n:::\n", "::: note\n*a*: *b*\n\n%s*[L]: H\n:::\n",
            "::: note \"*a*: *b*\"\n%s*[L]: H\n\nword \\...\n:::\n",
        ];
        foreach ($groups as $group) {
            foreach (['', "\nx\n", "\n" . self::RISKY] as $beside) {
                self::assertSame(sprintf($group, '') . $beside, $this->format(sprintf($group, '\\') . $beside, true));
            }
        }
    }

    private function assertCertifiedDocuments(string $group): void
    {
        foreach ([$group, $group . "\nx\n"] as $document) {
            self::assertSame($this->format($document, false), $this->format($document, true), $document);
        }
    }

    /**
     * As carve-js writes it. An image description and a code title hold their source as it is.
     */
    public function testEachPlaceBracesASpanThatHoldsItsMark(): void
    {
        foreach (self::slots() + self::containers() as $place => $around) {
            $group = $around[0] . '*/a */*' . ($around[2] ?? $around[1]) . "\n";
            $span = in_array($place, ['image', 'code title'], true) ? '*/a */*' : '{*/a */*}';
            foreach (['', "\n" . self::RISKY, "\n\\::: note\n# x\n\n" . self::RISKY] as $beside) {
                $written = $this->format($group . $beside, true);

                self::assertStringContainsString($span, $written, $place);
                self::assertSame($span === '*/a */*', !str_contains($written, '{*'), $place);
            }
        }
    }

    /**
     * @param list<string> $groups
     */
    private function assertCertified(array $groups): void
    {
        $together = implode("\n", $groups);
        foreach ([...$groups, $together] as $source) {
            foreach (["\n", "\n\\::: note\n# x\n\n"] as $between) {
                $document = $source . $between . self::RISKY;
                self::assertSame($this->format($document, false), $this->format($document, true), $document);
            }
        }
    }

    private function format(string $source, bool $certifies): string
    {
        $session = new WriteSession(new TextWriteContext());
        $session->certifiesGroups = $certifies;

        return $session->format($source);
    }
}
