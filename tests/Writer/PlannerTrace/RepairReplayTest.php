<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer\PlannerTrace;

use MarkupCarve\Carve\Json\CarveTreeError;
use MarkupCarve\Carve\Test\Support\ReadonlyTree;
use MarkupCarve\Carve\Test\Support\WrittenAs;
use MarkupCarve\Carve\Writer\Check\TreeGroupWriter;
use MarkupCarve\Carve\Writer\Check\TreeSpell;
use MarkupCarve\Carve\Writer\Check\WriterState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Random trees of paragraphs (`fixtures/carve-js-repairs.jsonl`) written group by group through `Writer\Check\Passes`
 * must give the source and the loss of carve-js `writeTreeWithStats` on its repair path. Records in `repairs-held.txt`
 * do not match yet; a held record that matches fails, so the list only shrinks.
 */
final class RepairReplayTest extends TestCase
{
    /**
     * C2-W-146 (carve#8355). Backslashes added to the earlier trace, by descending byte offset.
     *
     * @var array<string, list<int>>
     */
    private const TEXT_ESCAPES = [
        'flat7-8' => [6],
        'flat7-34' => [0],
        'flat7-45' => [10],
        'flat7-66' => [0],
        'flat7-70' => [0],
        'flat7-71' => [9],
        'flat7-84' => [10],
        'flat7-94' => [20],
        'flat7-106' => [0],
        'flat7-109' => [0],
        'flat7-117' => [23],
        'flat7-126' => [12],
        'flat7-134' => [11],
        'flat7-149' => [13],
        'flat7-154' => [9],
        'flat7-157' => [0],
        'flat7-158' => [0],
        'flat7-168' => [6],
        'flat7-180' => [16],
        'flat7-181' => [6],
        'flat7-189' => [12, 0],
        'flat7-190' => [12],
        'flat7-205' => [8, 0],
        'flat7-219' => [20],
        'flat7-220' => [0],
        'flat7-224' => [6],
        'flat7-225' => [0],
        'flat7-226' => [0],
        'flat7-248' => [7],
        'flat7-249' => [10],
        'flat7-252' => [0],
        'flat7-255' => [0],
        'flat7-262' => [12],
        'flat7-283' => [5],
        'flat7-288' => [7],
        'flat7-292' => [0],
        'flat7-294' => [6],
        'nested11-33' => [11],
        'nested11-48' => [0],
        'nested11-122' => [37],
        'nested11-123' => [0],
        'nested11-221' => [0],
        'nested11-292' => [0],
        'spans23-69' => [53],
        'spans23-74' => [0],
        'spans23-121' => [35],
        'spans23-160' => [125],
        'spans23-169' => [94],
    ];

    /**
     * @return iterable<string, array{string, list<array<string, mixed>>, string, bool}>
     */
    public static function records(): iterable
    {
        foreach (explode("\n", (string)file_get_contents(__DIR__ . '/fixtures/carve-js-repairs.jsonl')) as $line) {
            $record = $line === '' ? null : json_decode($line, true);
            if (!is_array($record) || !is_string($record['id'] ?? null) || !is_array($record['children'] ?? null)) {
                continue;
            }
            $children = [];
            foreach ($record['children'] as $child) {
                if (is_array($child)) {
                    $children[] = self::fields($child);
                }
            }
            $source = is_string($record['source'] ?? null) ? $record['source'] : '';

            yield $record['id'] => [$record['id'], $children, $source, ($record['lost'] ?? false) === true];
        }
    }

    /**
     * @param string $id
     * @param list<array<string, mixed>> $children
     * @param string $source
     * @param bool $lost
     */
    #[DataProvider('records')]
    public function testRepairMatchesCarveJs(string $id, array $children, string $source, bool $lost): void
    {
        // carve-js writes such a link with a loss; no readonly node holds it, so the writer refuses the tree (#6658).
        if (self::holdsLinkWithoutHref($children)) {
            try {
                ReadonlyTree::document(['type' => 'document', 'children' => $children]);
            } catch (CarveTreeError) {
                $this->addToAssertionCount(1);

                return;
            }
            self::fail("{$id}: a link without an href is no readonly node");
        }
        $actual = self::repair($children);
        // A highlight boundary is itself an equals sign, so no inner highlight pair opens here.
        if ($id === 'nested11-33') {
            $source = substr_replace($source, '', 26, 1);
        }
        // The plain fallback of carve-js braces this strong node; the record is older.
        if ($id === 'spans23-91') {
            $source = str_replace('[\\[ *\\`a=a{/  \\`_//}\\*b~~*[', '[\\[ {*\\`a=a{/  \\`_//}*b~~*}[', $source);
        }
        foreach (self::TEXT_ESCAPES[$id] ?? [] as $offset) {
            $source = substr_replace($source, '\\', $offset, 0);
        }
        $expected = [$source, $lost];
        if (isset(self::held()[$id])) {
            $this->assertNotSame($expected, $actual, "{$id} now matches carve-js: remove it from repairs-held.txt");

            return;
        }
        $this->assertSame($lost, $actual[1], $id);
        WrittenAs::assert($source, $actual[0], $id);
    }

    /**
     * Each paragraph is a group of its own, as `groupEnd` of carve-js makes it behind a blank line. A group that writes no
     * line is left out, and the next one starts the document.
     *
     * @param list<array<string, mixed>> $children
     *
     * @return array{string, bool}
     */
    private static function repair(array $children): array
    {
        $document = ReadonlyTree::written(['type' => 'document', 'children' => array_map(self::trimmed(...), $children)]);
        $written = [];
        $lost = false;
        foreach ($document->children() as $at => $group) {
            $w = new WriterState(new TreeSpell());
            $w->groupWriter = new TreeGroupWriter();
            $w->passes()->writeGroup($document, [$group], $written === []);
            $lost = $lost || $w->lost !== [];
            if ($w->lines !== []) {
                $written[] = implode("\n", $w->lines);
            }
        }

        return [implode("\n\n", $written) . "\n", $lost];
    }

    /**
     * C2-W-151 (carve-js `trimLineEnds`, which the document write runs before any group): the spaces and tabs that end
     * a text before a soft break or at the end of the paragraph are insignificant, and a text left empty goes.
     *
     * @param array<string, mixed> $paragraph
     *
     * @return array<string, mixed>
     */
    private static function trimmed(array $paragraph): array
    {
        $children = is_array($paragraph['children'] ?? null) ? array_values($paragraph['children']) : [];
        $kept = [];
        foreach ($children as $at => $child) {
            $next = $children[$at + 1] ?? null;
            $lineEnd = $next === null || (is_array($next) && ($next['type'] ?? null) === 'soft_break');
            if (is_array($child) && ($child['type'] ?? null) === 'text' && is_string($child['value'] ?? null) && $lineEnd) {
                $child['value'] = rtrim($child['value'], " \t");
                if ($child['value'] === '') {
                    continue;
                }
            }
            $kept[] = $child;
        }
        $paragraph['children'] = $kept;

        return $paragraph;
    }

    /**
     * @param array<mixed> $value
     *
     * @return array<string, mixed>
     */
    private static function fields(array $value): array
    {
        $fields = [];
        foreach ($value as $key => $item) {
            $fields[(string)$key] = $item;
        }

        return $fields;
    }

    /**
     * Whether a node at any depth is a link without an `href`, which older carve-js traces spell `destination`.
     */
    private static function holdsLinkWithoutHref(mixed $value): bool
    {
        if (!is_array($value)) {
            return false;
        }
        if (($value['type'] ?? null) === 'link' && !isset($value['href'])) {
            return true;
        }
        foreach ($value as $item) {
            if (self::holdsLinkWithoutHref($item)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, true>
     */
    private static function held(): array
    {
        $held = [];
        foreach (explode("\n", (string)file_get_contents(__DIR__ . '/repairs-held.txt')) as $line) {
            $line = trim($line);
            if ($line !== '' && $line[0] !== '#') {
                $held[$line] = true;
            }
        }

        return $held;
    }
}
