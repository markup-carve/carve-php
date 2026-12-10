<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088: where the bare form reads back, no backslash is placed. A braced opener in the text of a span that its
 * closer drops, the mark a bare brace takes, and the opener of a span written braced pair with nothing (C2-I-051,
 * C2-I-055, C2-I-060), and `{//}` holds nothing (C2-I-043); a brace glued before its span's closer takes that closer
 * (C2-I-057, C2-W-125 case one); a strong whose content ends with its mark is braced before the rounds (C2-W-069,
 * carve#6469) (carve-php#5776).
 */
final class SpanCloserDropsOpenerTest extends TestCase
{
    /**
     * The `write()` form of a supplied tree, which keeps the local layers until carve-php#7210, where it differs
     * from the carve-js form that `format()` writes.
     *
     * @var array<string, string>
     */
    private const SUPPLIED_TREE_WRITE = [
        'braced strong opening with a brace and its mark' => '.{*\\{*b*}\\**}x*z',
        'mark and letter behind a braced strong' => '{*\\{*b*}\\*a}',
        'slash and letter behind a braced emphasis in an emphasis' => '{/{/\\{/b/}\\/a}/}',
    ];

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideCanonical(): array
    {
        return [
            'reproduction 1 of #5776' => ['\\``c`* \\*/}{*{//}{/ **}', '\\``c`* */}{*{//}{/ **}'],
            'strong braced for its last star behind a star' => ['x \\*/}{*. **}', 'x */}{*. **}'],
            'strong braced for its last star holding braces' => ['x \\*/}{*{//}{/ **}', 'x */}{*{//}{/ **}'],
            'slash behind the brace mark in a strong' => ['*{//*//} c*', '*{//*//} c*'],
            'brace before a star in an emphasis' => ['}/{*/*}/', '}/{*/*}/'],
            'brace before a slash in a strong' => ['*a{/*©a/} c*', '*a{/*©a/} c*'],
            'star before a strong behind a letter' => ['.*a{* *} c*x*z', '.*a{* *} c*x*z'],
            'star before a strong holding a slash' => ['}*a{*\\/x y*}**z', '}*a{*/x y*}**z'],
            'slash before an emphasis behind a letter' => ['/a{/©a/} c/x /z', '/a{/©a/} c/x /z'],
            'strong ending in a brace and its mark' => ['*{**©*}x*z*z', '*{**©*}x*z*z'],
            'emphasis ending in a brace and its mark' => ['./{//*©/}/./z', './{//*©/}/./z'],
            // carve-js#5464 ruling B keeps the C2-W-125 trial behind strong in the reported kind's round.
            'braced strong opening with a brace and its mark' => ['.*{*b*\\**}x*z', '.{*\\{*b*}**}x*z'],
            'empty braced strong inside a strong' => ['*}/{**}{**{* // /z', '*}/{**}{**{* // /z'],
            'empty braced emphasis inside a strong before a slash' => ['\\``c`* {*{/{//}{/ b/c.**}}', '\\``c`* {*{/{//}{/ b/c.**}}'],
            'text brace before a strong holding an empty braced emphasis' => ['\\``c`* {/*{//} {/  **^*|', '\\``c`* {/*{//} {/  **^*|'],
            'brace glued before the closer of a subscript' => ['{, \\^\\{\\{,,} ', '{, ^{\\{,,}'],
            'brace glued before the closer of a highlight' => ['{=a\\{=}', '{=a\\{=}'],
            'empty braced superscript in the text' => ['\\{^^},}^},', '{^^},}^},'],
            'empty braced subscript in quoted text' => ['> ,{,,},,}a,,^},,}', '> ,{,,},,}a,,^},,}'],
            'empty braced strong in the text of an emphasis' => ['x {/{**}*}}', 'x {/{**}*}}'],
            // carve-php#6305: no trial behind an escaped brace before the node's own closer, as carve-js writes it.
            'slash closer text behind an emphasis ending in braces' => ['{/a{\\{/}/}', '{/a{\\{/}/}'],
            'star closer text behind a strong ending in braces' => ['{*a{\\{*}*} b', '{*a{\\{*}*} b'],
            'closer text with nothing past it behind a braced strong' => ['{*\\{*b*}**}', '{*\\{*b*}**}'],
            'mark and letter behind a braced strong' => ['{*\\{*b*}*a}', '{*\\{*b*}*a}'],
            'double brace behind an emphasis in a strong' => ['{*/a/\\{\\{*}', '*/a/{\\{*'],
            // carve-php#6320: the trial behind the node is kept only where the mark could open, as carve-js keeps it.
            'lone star behind a braced strong in a strong' => ['{*{*\\{*b*}**}*}', '{*{*\\{*b*}**}*}'],
            'lone star behind a braced strong' => ['{*\\{*b*}*', '{*\\{*b*}*'],
            'star and space behind a braced strong' => ['x {*\\{*b*}* y', 'x {*\\{*b*}* y'],
            'lone slash behind a braced emphasis' => ['{/\\{/b/}/', '{/\\{/b/}/'],
            'star and letter behind a braced strong in link text' => ['[{*\\{*b*}*a}](u)', '[{*\\{*b*}*a}](u)'],
            'star and letter behind a braced strong in an underline' => ['{_{*\\{*b*}*a}_}', '{_{*\\{*b*}*a}_}'],
            'slash and letter behind a braced emphasis in an emphasis' => ['{/{/\\{/b/}/a}/}', '{/{/\\{/b/}/a}/}'],
            'strong ending in a brace and its mark beside stars' => ['{**{*b\\{**}**}', '{**{*b\\{**}**}'],
            'braced emphasis opener beside escaped stars' => ['{*{/\\*{/ /\\*/}*}', '{*\\{/\\*{/ /\\*/}*}'],
        ];
    }

    #[DataProvider('provideCanonical')]
    public function testFormatPlacesOnlyTheProcedureBackslashes(string $source, string $expected): void
    {
        $result = Carve::formatWithDiagnostics($source);
        self::assertSame($expected . "\n", $result->source);
        self::assertSame([], $result->diagnostics);
        $tree = json_decode(Carve::encodeTree(Carve::parse($source)), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame((self::SUPPLIED_TREE_WRITE[$this->dataName()] ?? $expected) . "\n", Carve::write(Opts::doc($tree)));
        self::assertSame(Carve::render($source), Carve::render($expected));
    }

    /**
     * Codex review of #5864: a strong braced for its trailing backslash, and braces with a node beside them. The form
     * of these is not pinned; it must read back without a diagnostic, through `format()` and `write()`.
     *
     * @return array<string, array{string}>
     */
    public static function provideReadBack(): array
    {
        return [
            'strong ending in a backslash with a brace inside' => ['*[{*\\\\*'],
            'strong holding a brace before an emphasis' => ['*{*/[/*'],
            'brace behind a subscript in an emphasis' => ['} {*/{,\\\\,}{*/[*} y'],
        ];
    }

    #[DataProvider('provideReadBack')]
    public function testWritesAFormThatReadsBack(string $source): void
    {
        $result = Carve::formatWithDiagnostics($source);
        self::assertSame([], $result->diagnostics);
        self::assertSame(Carve::render($source), Carve::render($result->source));
        $tree = json_decode(Carve::encodeTree(Carve::parse($source)), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(Carve::render($source), Carve::render(Carve::write(Opts::doc($tree))));
    }
}
