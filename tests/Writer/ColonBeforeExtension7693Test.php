<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-X-023, C2-X-049, C2-I-129, C2-W-117: what stands before an extension is spelled for it whatever else the paragraph
 * loses.
 */
final class ColonBeforeExtension7693Test extends TestCase
{
    /**
     * @var string
     */
    private const STRONG = '{"type":"strong","children":[]}';

    /**
     * @var string
     */
    private const COMMENT = '{"type":"comment","form":"braced","value":"x"}';

    /**
     * @var string
     */
    private const SYMBOL = '{"type":"symbol","name":"s"}';

    /**
     * @return array<string, array{array<string>, string, array<string>}>
     */
    public static function cases(): array
    {
        $core = '{"type":"inline_extension","name":"wiki","children":[' . self::text('b') . ']}';
        $reference = '{"type":"link","href":"/u","key":"","namespace":"link","refForm":"collapsed","children":[]}';

        return [
            'comment and empty strong behind a letter' => [
                [self::text('AD'), self::COMMENT, self::STRONG, self::wiki('a', self::text('different'))],
                "AD{% x %}different\n",
                ['structure-unspellable 2', 'structure-unspellable 3'],
            ],
            'comments around an empty strong' => [
                [self::text('AD'), self::COMMENT, self::STRONG, self::COMMENT, self::wiki('a', self::text('different'))],
                "AD{% x %}{% x %}different\n",
                ['structure-unspellable 2', 'structure-unspellable 4'],
            ],
            'colon beside a lost fallback' => [
                [self::text('A:'), self::wiki('b c', self::text('zz')), self::text(' A'), self::wiki('b c', self::SYMBOL)],
                "A\\::wiki[b c] A:s:\n",
                ['structure-unspellable 3', 'structure-unspellable 3/fallback/0'],
            ],
            'colon before a core extension beside a lost symbol' => [
                [self::text('A:'), $core, self::text(' A'), self::SYMBOL],
                "A\\::wiki[b] A:s:\n",
                ['structure-unspellable 3'],
            ],
            'colon in a strong beside a lost symbol' => [
                [
                    self::text('A'),
                    self::SYMBOL,
                    self::text(' '),
                    '{"type":"strong","children":[' . self::text('q:') . ',' . $core . ']}',
                ],
                "A:s: *q\\::wiki[b]*\n",
                ['structure-unspellable 1'],
            ],
            'colon, comment and empty strong' => [
                [self::text('A:'), self::COMMENT, self::STRONG, $core],
                "A\\:{% x %}:wiki[b]\n",
                ['structure-unspellable 2'],
            ],
            'colon and empty reference' => [
                [self::text('A:'), $reference, $core],
                "A\\::wiki[b]\n",
                ['structure-unspellable 1'],
            ],
            'colon before an extension without a source' => [
                [
                    self::text('A:'),
                    self::sourceless(self::text(':wiki[b]')),
                ],
                "A::wiki[b]\n",
                ['structure-unspellable 1'],
            ],
            'fallback without a source that completes an extension' => [
                [
                    self::text(':'),
                    self::sourceless(self::text('name')),
                    '{"type":"span","children":[' . self::text('b') . ']}',
                ],
                "\\:name[b]{}\n",
                ['structure-unspellable 1'],
            ],
            'extension without a source and with an empty fallback' => [
                [self::text('A:'), self::sourceless(''), $core],
                "A\\::wiki[b]\n",
                ['structure-unspellable 1'],
            ],
            'empty fallback before text that completes an extension' => [
                [self::text(':'), self::sourceless(''), self::text('wiki[x]')],
                "\\:wiki[x]\n",
                ['structure-unspellable 1'],
            ],
            'fallback that completes a definition list' => [
                [self::text(':'), self::sourceless(self::text(': t')), '{"type":"soft_break"}', self::text(': d')],
                "\\:\\: t\n\\: d\n",
                ['structure-unspellable 1'],
            ],
            'comment in the fallback before a colon' => [
                [self::text('A:'), self::sourceless(self::COMMENT . ',' . self::text(':wiki[b]'))],
                "A:{% x %}:wiki[b]\n",
                ['structure-unspellable 1'],
            ],
            'colon before a span' => [
                [self::text('A:'), '{"type":"span","children":[]}', $core, self::text(' A'), self::SYMBOL],
                "A:[]{}:wiki[b] A:s:\n",
                ['structure-unspellable 4'],
            ],
            'core extension behind a letter beside another lost node' => [
                [self::text('AD'), self::COMMENT, self::STRONG, $core],
                "AD{% x %}:wiki[b]\n",
                ['structure-unspellable 2', 'structure-unspellable 3'],
            ],
        ];
    }

    /**
     * @param array<string> $inlines
     * @param string $source
     * @param array<string> $losses The code of each loss and its path below the paragraph.
     */
    #[DataProvider('cases')]
    public function testSpellsWhatStandsBeforeAnExtension(array $inlines, string $source, array $losses): void
    {
        $content = implode(',', $inlines);
        $extensions = str_contains($content, 'carve.wiki')
            ? '"extensions":[{"name":"carve.wiki","version":"1","required":false,"slots":[]}],' : '';
        $written = Carve::writeWithDiagnostics(Carve::decodeTree(
            '{"type":"document","astVersion":"3.0",' . $extensions . '"children":[{"type":"paragraph","children":[' . $content . ']}]}',
        ));

        self::assertSame($source, $written->source);
        self::assertSame($losses, array_map(
            static fn (Diagnostic $entry): string => $entry->code->value . ' '
                . substr((string)$entry->path, strlen('/children/0/children/')),
            $written->diagnostics,
        ));
    }

    private static function sourceless(string $fallback): string
    {
        return '{"type":"inline_extension","name":"carve.wiki","version":"1","props":{"target":"a"},"children":[],"fallback":['
            . $fallback . ']}';
    }

    private static function text(string $value): string
    {
        return '{"type":"text","value":"' . $value . '"}';
    }

    private static function wiki(string $body, string $fallback): string
    {
        return '{"type":"inline_extension","name":"carve.wiki","version":"1","props":{"target":"a"},"children":[],'
            . '"fallback":[' . $fallback . '],"source":{"form":"inline","name":"wiki","body":"' . $body . '"}}';
    }
}
