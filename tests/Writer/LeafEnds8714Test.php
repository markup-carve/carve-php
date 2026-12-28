<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Ruby;
use MarkupCarve\Carve\Ast\Node\RubyPair;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The breaks at the end of a leaf (carve#8714) and in the title of a code block (carve#8713).
 */
final class LeafEnds8714Test extends TestCase
{
    /**
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     * @param string $source
     * @param list<int> $losses
     */
    #[DataProvider('ends')]
    public function testLeavesOneBlankLine(array $nodes, string $source, array $losses): void
    {
        $z = new Paragraph([new Text('z')]);
        $heading = Carve::writeWithDiagnostics(new Document([new Heading($nodes, 1), $z]));
        $quote = Carve::writeWithDiagnostics(new Document([new BlockQuote([new Paragraph($nodes), $z])]));
        $paragraph = Carve::writeWithDiagnostics(new Document([new Paragraph($nodes), $z]));
        $paths = static fn (string $leaf): array => array_map(
            static fn (int $at): string => 'structure-unspellable ' . $leaf . '/children/' . $at,
            $losses,
        );

        self::assertSame([$source . "\n\nz\n", $paths('/children/0')], [$paragraph->source, self::losses($paragraph->diagnostics)]);
        self::assertSame(['= ' . $source . "\n\nz\n", $paths('/children/0')], [$heading->source, self::losses($heading->diagnostics)]);
        self::assertSame(
            ['> ' . $source . "\n>\n> z\n", $paths('/children/0/children/0')],
            [$quote->source, self::losses($quote->diagnostics)],
        );
    }

    /**
     * @return iterable<string, array{list<\MarkupCarve\Carve\Ast\InlineContent>, string, list<int>}>
     */
    public static function ends(): iterable
    {
        [$a, $empty, $soft, $hard] = [new Text('a'), new Text(''), new SoftBreak(), new HardBreak()];

        yield 'soft break' => [[$a, $soft], 'a', [1]];
        yield 'soft break and empty text' => [[$a, $soft, $empty], 'a', [1, 2]];
        yield 'two soft breaks' => [[$a, $soft, $soft], 'a', [1, 2]];
        yield 'empty text between soft breaks' => [[$a, $soft, $empty, $soft], 'a', [1, 2, 3]];
        yield 'an empty text joins the text before it' => [[$a, $empty, $soft], 'a', [2]];
        yield 'soft break behind a hard break' => [[$a, $hard, $soft], 'a\\', [2]];
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $title
     */
    #[DataProvider('titles')]
    public function testLeavesOutACodeTitleWithABreak(array $title): void
    {
        $written = Carve::writeWithDiagnostics(new Document([new CodeBlock("a\n", syntax: 'php', title: $title)]));

        self::assertSame(
            ["```php\na\n```\n", ['field-unspellable /children/0/title']],
            [$written->source, self::losses($written->diagnostics)],
        );
    }

    /**
     * @return iterable<string, array{list<\MarkupCarve\Carve\Ast\InlineContent>}>
     */
    public static function titles(): iterable
    {
        yield 'hard break' => [[new Text('x'), new HardBreak()]];
        yield 'soft break' => [[new Text('x'), new SoftBreak(), new Text('y')]];
        yield 'break in a strong' => [[new Strong([new Text('x'), new HardBreak()])]];
        yield 'break in a ruby base' => [[new Ruby([new RubyPair([new Text('x'), new SoftBreak(), new Text('y')], [new Text('z')])])]];
        yield 'break in a ruby annotation' => [[new Ruby([new RubyPair([new Text('x')], [new HardBreak(), new Text('z')])])]];
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return list<string>
     */
    private static function losses(array $diagnostics): array
    {
        return array_map(static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path, array_values($diagnostics));
    }
}
