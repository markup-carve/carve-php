<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Extension\FencedRender;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TextLintEscapes8355Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function warnings(): array
    {
        return [
            'bare-html-tag' => ['\<u\>', '\<u>'],
            'unclosed-inline-emphasis' => ['\*2024', '\*2024'],
            'emphasis-marker-before-attributes' => ['\~\{v\}', '\~{v}'],
            'block-marker-as-text' => ['\{v\}\%%', '\{v}%%'],
            'table-shaped-paragraph' => ['- \|..\%%', '- \|..%%'],
        ];
    }

    #[DataProvider('warnings')]
    public function testWarning(string $input, string $expected): void
    {
        $this->checkSpelling($input, $expected);
        foreach (Carve::lint($expected . "\n") as $entry) {
            $this->assertSame(Severity::Hint, $entry->severity);
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function contexts(): array
    {
        return [
            'ordinary text' => ['Plain words and 2024.', 'Plain words and 2024.'],
            'span closer' => ['*a * b*{.c}', '*a * b*{.c}'],
            'opaque' => ['`<i> *word`', '`<i> *word`'],
            'protected title' => ['[x](/url "<u>") <b>', '[x](/url "<u>") <b>'],
            'unicode' => ['> - 🚀 <i> and </i>', '> - 🚀 \<i> and \</i>'],
            'later group' => ["{#z} text\n\n<u>", "{#z} text\n\n\\<u>"],
            'mask' => ['*one `*`', '\*one `*`'],
            'last mark' => ['*one *two', '*one \*two'],
            'group rollback' => ['{#z} _word_', '{#z} _word_'],
            'caret rollback' => ["{#z} text\n^ cap", "{#z} text\n^ cap"],
            'successive rounds' => ['_word_ <b> ~{v}', '\_word_ \<b> \~{v}'],
            'highlight boundary' => ['{==<i>foo= bar=}', '{==\<i>foo= bar=}'],
            'fence title' => ["``` \"**{v}x**\"\ncode\n```", "``` \"\\*\\*{v}x**\"\ncode\n```"],
            'controls' => [
                "%% carve-lint-disable-next-line bare-html-tag\n<u>",
                "%% carve-lint-disable-next-line bare-html-tag\n\\<u>",
            ],
        ];
    }

    #[DataProvider('contexts')]
    public function testContext(string $input, string $expected): void
    {
        $this->checkSpelling($input, $expected);
    }

    public function testLongRunsExposeOnlyTheNextWritableMark(): void
    {
        $this->checkSpelling(str_repeat('<i>', 80), str_repeat('\<i>', 80));
        $this->checkSpelling(str_repeat('<a ', 100) . '<b>', str_repeat('\<a ', 100) . '\<b>');
        $this->checkSpelling(trim(str_repeat('[x](u) *x ', 80)), trim(str_repeat('[x](u) \*x ', 80)));
        $this->checkSpelling(trim(str_repeat('=<i>foo= ', 80)), trim(str_repeat('\=\<i>foo= ', 80)));
        $this->checkSpelling('<a> <b>' . "\n" . '{#z}{k=<i>}', '\<a> <b>' . "\n" . '{#z}{k=\<i>}');
        $this->checkSpelling('[x](u "<a y") <b> <c>', '[x](u "<a y") \<b> <c>');
    }

    public function testClaimedFenceKeepsTheSameTitleWithOrWithoutTheRegistry(): void
    {
        $options = Opts::of(['extensions' => [FencedRender::mermaid()]]);
        $input = "```mermaid \"**{v}x**\"\nx\n```\n";
        $expected = "```mermaid \"\\*\\*{v}x**\"\nx\n```\n";
        $this->assertSame($expected, Carve::format($input, $options));
        $this->assertSame($expected, Carve::write(Carve::parse($input, $options)));
        $this->assertSame($expected, Carve::format($expected, $options));
        $this->assertSame(Carve::render($input, $options), Carve::render($expected, $options));
    }

    private function checkSpelling(string $input, string $expected): void
    {
        $output = $expected . "\n";
        $this->assertSame($output, Carve::format($input));
        $this->assertSame($output, Carve::write(Carve::parse($input)));
        $this->assertSame($output, Carve::format($output));
        $this->assertSame(Carve::render($input), Carve::render($output));
    }
}
