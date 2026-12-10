<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#7847 (C2-W-159, C2-W-088): the text of a snippet definition is inline content, so a construct it would read
 * as takes the escape it takes in a paragraph, with no loss. Blanks behind the marker stay in the value (C2-B-236).
 */
final class SnippetDefinitionEscape7847Test extends TestCase
{
    /**
     * @return array<string, array{array<mixed>, string}>
     */
    public static function provideDefinitions(): array
    {
        $text = static fn (string $value): array => [['type' => 'text', 'value' => $value]];

        return [
            'carve#7847 span' => [$text('a [d]{e}'), '{$v}: a \\[d]{e}' . "\n"],
            'span first' => [$text('[d]{e}'), '{$v}: \\[d]{e}' . "\n"],
            'link' => [$text('a [d](u)'), '{$v}: a \\[d](u)' . "\n"],
            'inline note' => [$text('a ^[d]'), '{$v}: a ^\\[d]' . "\n"],
            'footnote reference' => [$text('a [^d]'), '{$v}: a \\[^d]' . "\n"],
            'class attribute' => [$text('a [d]{.c}'), '{$v}: a \\[d]{.c}' . "\n"],
            'strong' => [$text('a *b* x'), '{$v}: a \\*b* x' . "\n"],
            'bracket that forms nothing' => [$text('a [d] x'), '{$v}: a [d] x' . "\n"],
            'blanks behind the marker' => [$text('  a [d]{e}'), '{$v}:   a \\[d]{e}' . "\n"],
            'one blank, a longer bracket' => [$text(' x [ddd]{e}'), '{$v}:  x \\[ddd]{e}' . "\n"],
            'blanks before an underscore pair' => [$text('  a _b_'), '{$v}:   a \\_b_' . "\n"],
            'blank text before a node' => [[...$text('  '), ['type' => 'emphasis', 'children' => $text('b')]], '{$v}:   /b/' . "\n"],
            'behind a code span' => [[['type' => 'code', 'value' => 'k'], ...$text('[d]{e}')], '{$v}: `k`\\[d]{e}' . "\n"],
        ];
    }

    /**
     * @param array<mixed> $children
     * @param string $expected
     */
    #[DataProvider('provideDefinitions')]
    public function testDefinitionTextTakesTheParagraphEscape(array $children, string $expected): void
    {
        $definition = ['type' => 'snippet_definition', 'name' => 'v', 'children' => $children];
        $tree = ['type' => 'document', 'astVersion' => '3.0', 'children' => [$definition]];

        $result = Carve::writeWithDiagnostics(Opts::doc($tree));

        $this->assertSame([], $result->diagnostics);
        $this->assertSame($expected, $result->source);
        $read = json_decode(Carve::encodeTree(Carve::parse($result->source)), true);
        $this->assertIsArray($read);
        $blocks = $read['children'] ?? null;
        $this->assertIsArray($blocks);
        $read = $blocks[0] ?? null;
        $this->assertIsArray($read);
        $this->assertSame(self::withoutPos($children), self::withoutPos($read['children'] ?? null));
    }

    /**
     * @param mixed $node
     *
     * @return mixed
     */
    private static function withoutPos(mixed $node): mixed
    {
        if (!is_array($node)) {
            return $node;
        }
        unset($node['pos']);
        $node = array_map(self::withoutPos(...), $node);
        if (!array_is_list($node)) {
            ksort($node);
        }

        return $node;
    }
}
