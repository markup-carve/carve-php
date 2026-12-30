<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Writer\TextWriteContext;
use MarkupCarve\Carve\Writer\WriteSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#8041: a code span is written without its blank lines, so it may end up on one line and has no line behind it
 * to read. Each such span read the rest of the paragraph.
 */
final class CodeBlankLineWork8041Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function values(): array
    {
        return [
            'only a blank line' => ["a\n\nb", '`a  b` x '],
            'a line break too' => ["a\n\nb\nc", "`a  b\nc` x "],
        ];
    }

    #[DataProvider('values')]
    public function testReadsFewNodesBehindEachSpan(string $value, string $written): void
    {
        $few = $this->nodesRead($value, $written, 50);
        $many = $this->nodesRead($value, $written, 200);

        $this->assertLessThanOrEqual(4 * $few + 10, $many);
    }

    private function nodesRead(string $value, string $written, int $times): int
    {
        $children = [];
        for ($i = 0; $i < $times; $i++) {
            array_push($children, ['type' => 'code', 'value' => $value], ['type' => 'text', 'value' => ' x ']);
        }
        $tree = ['type' => 'document', 'astVersion' => '3.0', 'children' => [['type' => 'paragraph', 'children' => $children]]];
        $text = new TextWriteContext();
        $result = (new WriteSession($text))->writeWithDiagnostics(Carve::decodeTree(json_encode($tree, JSON_THROW_ON_ERROR)));

        $this->assertSame(rtrim(str_repeat($written, $times)) . "\n", $result->source);

        return $text->nodesReadBehindSpans;
    }
}
