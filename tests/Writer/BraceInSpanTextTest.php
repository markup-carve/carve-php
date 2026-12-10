<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088: a brace that opens nothing stays bare, as carve-js writes it: in the text of emphasis or strong inside
 * link text (carve-php#6318), beside a later node of the same mark, behind a node before a character that starts no
 * attribute block (C2-I-036, carve-php#6319), and before a node whose bare closer it would take (carve-php#6326).
 */
final class BraceInSpanTextTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function provideCanonical(): array
    {
        return [
            'double brace in emphasis in link text' => ['[/{{/](u)', '[/{{/](u)'],
            'brace run before the closer in link text' => ['[{/a\\{\\{/}/}](u)', '[{/a{\\{/}/}](u)'],
            'brace run in strong in link text' => ['[{*a{{\\{*}*}](u)', '[{*a{{\\{*}*}](u)'],
            'brace before a slash beside an emphasis' => ['{_{/a{{/}/}x_}', '{_{/a{{/}/}x_}'],
            'brace run beside a nested emphasis' => ['{/{/a{{{/}/}/}', '{/{/a{{{/}/}/}'],
            'brace behind a strong before an emphasis' => ['{_{/*a*{{/}/}x_}', '{_{/*a*{{/}/}x_}'],
            'brace and tilde behind a code span' => ['*{{ `c`{~* {=a\\{=}', '*{{ `c`{~* {=a\\{=}'],
            'brace and tilde behind a code span in strong' => ['*a `c`{~b*', '*a `c`{~b*'],
            // carve-php#6326: a later node's bare closer before `}` is no certain closer; the node is written braced.
            'slash brace before an emphasis of a brace' => ['{/a{/\\{/}}', '{/a{/\\{/}}'],
            'slash brace glued before an emphasis' => ['{/{/b\\{/}}', '{/{/b\\{/}}'],
            'star brace before a strong of a brace' => ['{*a{*\\{*}}', '{*a{*\\{*}}'],
        ];
    }

    #[DataProvider('provideCanonical')]
    public function testWritesTheBracesCarveJsWrites(string $source, string $expected): void
    {
        $result = Carve::formatWithDiagnostics($source);
        self::assertSame($expected . "\n", $result->source);
        self::assertSame([], $result->diagnostics);
        $tree = json_decode(Carve::encodeTree(Carve::parse($source)), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($expected . "\n", Carve::write(Opts::doc($tree)));
        self::assertSame(Carve::render($source), Carve::render($expected));
    }

    /**
     * A brace before the span's own mark beside a later node of that mark keeps its backslash: left to the read-back,
     * the rounds refused these trees. Their form is not pinned; `write()` must read back without a diagnostic.
     *
     * @return array<string, array{string}>
     */
    public static function provideReadBack(): array
    {
        return [
            'slash brace beside a nested emphasis of slashes' => ['{//\\{/b{{///}/}'],
            'star brace beside a nested strong of a space' => ['{**\\{*b{{* *}*}'],
            'star brace run beside a nested strong' => ['{**\\{*b{{{*x*}*}'],
        ];
    }

    #[DataProvider('provideReadBack')]
    public function testWritesAFormThatReadsBack(string $source): void
    {
        $tree = json_decode(Carve::encodeTree(Carve::parse($source)), true, 512, JSON_THROW_ON_ERROR);
        $result = Carve::writeWithDiagnostics(Opts::doc($tree));
        self::assertSame([], $result->diagnostics);
        self::assertSame(Carve::render($source), Carve::render($result->source));
    }
}
