<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#7250: C2-I-036 gives these atoms no attribute block, so C2-W-117 leaves the field out and reports it once.
 */
final class NoHostAttributes7250Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function atoms(): array
    {
        return [
            'hard break' => ["a\\\nb", "a\\\nb\n"],
            'soft break' => ["a\nb", "a\nb\n"],
            'mention' => ['a @bob b', "a @bob b\n"],
            'tag' => ['a #bob b', "a #bob b\n"],
            'smart punctuation' => ['a ... b', "a ... b\n"],
            'comment' => ['a {% x %} b', "a {% x %} b\n"],
            'raw inline' => ['a `<b>`{=html} b', "a `<b>`{=html} b\n"],
            'hard break at a line start' => ["\\\na b", "\\\na b\n"],
        ];
    }

    #[DataProvider('atoms')]
    public function testWritesNoAttributeBlockOnItsAtom(string $source, string $written): void
    {
        $fields = [
            ['attrs', ['keyValues' => [['aria-label', 'K']]]],
            ['attrs', ['id' => 'i', 'classes' => ['c']]],
            ['lang', 'de'],
        ];
        foreach ($fields as [$field, $value]) {
            foreach ([true, false] as $reads) {
                $tree = json_decode(Carve::encodeTree(Carve::parse($source)), true, 512, JSON_THROW_ON_ERROR);
                $children = $tree['children'][0]['children'];
                $at = 0;
                while ($children[$at]['type'] === 'text') {
                    $at++;
                }
                $tree['children'][0]['children'][$at][$field] = $value;
                $result = Writer::writeWithDiagnostics($tree, readsSupplied: $reads);
                self::assertSame($written, $result->source);
                self::assertSame(
                    [['field-unspellable', "/children/0/children/$at/$field"]],
                    array_map(static fn (Diagnostic $d): array => [$d->code->value, (string)$d->path], $result->diagnostics),
                );
            }
        }
    }
}
