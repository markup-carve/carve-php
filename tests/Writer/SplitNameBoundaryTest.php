<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Mention;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Tag;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Node\Underline;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SplitNameBoundaryTest extends TestCase
{
    /**
     * @return iterable<string, array{\MarkupCarve\Carve\Ast\Node\Tag|\MarkupCarve\Carve\Ast\Node\Mention, bool, string, string}>
     */
    public static function names(): iterable
    {
        foreach (['#' => new Tag('tag'), '@' => new Mention('tag', 'user')] as $sigil => $name) {
            foreach ([false, true] as $underline) {
                foreach (['.', '-', '_', '..', '--', '.-'] as $prefix) {
                    foreach (['word', '.word', '-w', '1', 'é', ' x'] as $tail) {
                        $case = ($underline ? 'underline ' : '') . $sigil . 'tag' . $prefix . ' | ' . $tail;

                        yield $case => [$name, $underline, $prefix, $tail];
                    }
                }
            }
        }
    }

    #[DataProvider('names')]
    public function testGeneratedSourceKeepsTheName(Tag|Mention $name, bool $underline, string $prefix, string $tail): void
    {
        $split = [$name, new Text($prefix), new Text($tail, id: 'word')];
        $document = new Document([new Paragraph($underline ? [new Underline($split)] : $split)]);
        $source = Writer::writeWithDiagnostics($document, readsSupplied: false)->source;
        $joined = [$name, new Text($prefix . $tail)];
        $expected = new Paragraph($underline ? [new Underline($joined)] : $joined);
        self::assertEquals([$expected], Carve::parse($source, positions: false)->children, $source);
    }
}
