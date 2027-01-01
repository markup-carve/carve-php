<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-117, C2-W-124: a loss in a cell with a line comment is reported where it is, also with the authored layout.
 */
final class CellCommentLossLayout7806Test extends TestCase
{
    /**
     * @param string $source
     * @param list<array<string, mixed>> $added
     * @param string $written
     * @param list<string> $losses
     */
    #[DataProvider('cells')]
    public function testTheLossesAreNamedWithoutARefusal(string $source, array $added, string $written, array $losses): void
    {
        $parsed = Carve::parseWithLayout($source);
        $tree = json_decode(Carve::encodeTree($parsed->tree), true, 512, JSON_THROW_ON_ERROR);
        $content = &$tree['children'][0]['children'][0]['children'][0]['children'][0]['children'][0]['children'];
        array_push($content, ...$added);
        unset($content);
        $supplied = Carve::decodeTree(json_encode($tree, JSON_THROW_ON_ERROR));

        $result = Carve::writeWithDiagnostics($supplied, null, $parsed->layout);

        $this->assertSame($written, $result->source);
        $this->assertSame($losses, array_map(
            static fn ($entry): string => $entry->code->value . ' ' . $entry->path,
            $result->diagnostics,
        ));
    }

    /**
     * @return iterable<string, array{string, list<array<string, mixed>>, string, list<string>}>
     */
    public static function cells(): iterable
    {
        $at = '/children/0/children/0/children/0/children/0/children/0/children/';
        $text = ['type' => 'text', 'value' => 'c'];
        $ruby = [
            'type' => 'ruby',
            'pairs' => [['type' => 'ruby_pair', 'base' => [$text], 'annotation' => [['type' => 'text', 'value' => 'a']]]],
        ];

        yield 'text behind the comment' => [
            "| a %% y\\ |\n",
            [['type' => 'hard_break'], $text],
            "| a %% y\\\\ c |\n",
            ["field-unspellable {$at}1/value", "structure-unspellable {$at}2", "field-unspellable {$at}3/value"],
        ];

        yield 'ruby on a continuation line' => [
            "| %% x |\n+ b |\n",
            [['type' => 'hard_break'], $ruby],
            "| %% x |\n+ b\\ |\n+ c(a) |\n",
            ["structure-unspellable {$at}3"],
        ];
    }
}
