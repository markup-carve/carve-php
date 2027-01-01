<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-I-089, C2-W-088: the key `^` of a collapsed reference reads back only behind a bare text `^[`, and the other marks
 * of the text beside it take the escapes.
 */
final class CaretKeyBesideMarks7806Test extends TestCase
{
    /**
     * @param array<int, array<string, mixed>> $children
     * @param string $source
     */
    #[DataProvider('contents')]
    public function testTheKeyReadsBack(array $children, string $source): void
    {
        $tree = $this->tree($children);

        $written = Carve::writeWithDiagnostics($tree);

        $this->assertSame($source . "\n", $written->source);
        $this->assertSame([], $written->diagnostics);
        $this->assertSame($this->shape($tree), $this->shape(Carve::parse($written->source)));
    }

    /**
     * @return iterable<string, array{array<int, array<string, mixed>>, string}>
     */
    public static function contents(): iterable
    {
        $key = [
            'type' => 'link',
            'key' => '^',
            'namespace' => 'link',
            'refForm' => 'collapsed',
            'children' => [self::text('^')],
        ];
        $quote = ['type' => 'smart_punctuation', 'kind' => 'left_double_quote', 'glyph' => '“', 'source' => '"'];
        $strong = ['type' => 'strong', 'children' => [self::text('b')]];

        yield 'an open brace and a class' => [
            [self::text('{^['), $key + ['attrs' => ['classes' => ['c']]]],
            '\{^[[^][]{.c}',
        ];

        yield 'an open brace and an open note behind it' => [
            [self::text('[{^['), $key, self::text('^[')],
            '[\{^[[^][]^[',
        ];

        yield 'a backtick before the note' => [
            [self::text('`'), $strong, self::text('{^[ '), $key + ['attrs' => ['keyValues' => [['k', '{']]]]],
            '\`*b*\{^[ [^][]{k={}',
        ];

        yield 'backticks on the line behind it' => [
            [self::text('%%{k="{'), $quote, self::text('}^[[]'), ['type' => 'soft_break'], self::text('`` '), $key],
            '\%\%\{k\=\"\{"\}^[[]' . "\n" . '\`\` [^][]',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function text(string $value): array
    {
        return ['type' => 'text', 'value' => $value];
    }

    /**
     * @param array<int, array<string, mixed>> $children
     */
    private function tree(array $children): Node
    {
        return Carve::decodeTree((string)json_encode([
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [['type' => 'paragraph', 'children' => $children]],
        ]));
    }

    private function shape(Node $tree): string
    {
        $json = (string)preg_replace('/"(?:pos":\{[^{}]*\}|srcByteLength":\d+|stages":\[[^\]]*\]),?/', '', Carve::encodeTree($tree));

        return str_replace(',}', '}', $json);
    }
}
