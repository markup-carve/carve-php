<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\WriterTree;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-117 (carve#8754): below another entry of its list, a term leaves out its attribute line, which reads back as text
 * or ends the list. The loss is reported once.
 */
final class TermAttributes8754Test extends TestCase
{
    /**
     * @var array<string, mixed>
     */
    private const ATTRS = ['attrs' => ['id' => 'm', 'classes' => ['c']]];

    /**
     * @param array<string, mixed> $block
     * @param string $source
     * @param list<string> $losses
     */
    #[DataProvider('lists')]
    public function testWritesTheList(array $block, string $source, array $losses): void
    {
        $written = Carve::writeWithDiagnostics(WriterTree::document(['type' => 'document', 'children' => [$block]]));
        $found = [];
        foreach ($written->diagnostics as $loss) {
            $found[] = $loss->code . ' ' . $loss->path;
        }

        self::assertSame([$source, $losses], [$written->source, $found]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, list<string>}>
     */
    public static function lists(): iterable
    {
        $plain = ":: t\n: x\n:: u\n: y\n";
        foreach (['attrs' => self::ATTRS['attrs'], 'lang' => 'de', 'dir' => 'rtl'] as $field => $value) {
            yield $field . ' behind a description' => [
                self::list(self::term('t'), self::description('x'), self::term('u', [$field => $value]), self::description('y')),
                $plain,
                ['field-unspellable /children/0/children/2/' . $field],
            ];
        }

        yield 'behind a term, in a quote' => [
            ['type' => 'block_quote', 'children' => [self::list(self::term('t'), self::term('u', self::ATTRS), self::description('y'))]],
            "> :: t\n> :: u\n> : y\n",
            ['field-unspellable /children/0/children/0/children/1/attrs'],
        ];

        yield 'behind a comment' => [
            self::list(
                self::term('t'),
                self::description('x'),
                ['type' => 'comment', 'form' => 'line', 'value' => 'z'],
                self::term('u', self::ATTRS),
                self::description('y'),
            ),
            ":: t\n: x\n\n%% z\n:: u\n: y\n",
            ['structure-unspellable /children/0/children/2', 'field-unspellable /children/0/children/3/attrs'],
        ];

        yield 'behind a nested list, whose first term keeps its line' => [
            self::list(
                self::term('t', self::ATTRS),
                self::description('x', self::list(self::term('i', self::ATTRS), self::description('j'))),
                self::term('u', self::ATTRS),
            ),
            "{#m .c}\n:: t\n: x\n\n  {#m .c}\n  :: i\n  : j\n:: u\n",
            [
                'field-unspellable /children/0/children/0/attrs',
                'field-unspellable /children/0/children/1/children/1/children/0/attrs',
                'field-unspellable /children/0/children/2/attrs',
            ],
        ];
    }

    /**
     * @param array<string, mixed> ...$entries
     *
     * @return array<string, mixed>
     */
    private static function list(array ...$entries): array
    {
        return ['type' => 'definition_list', 'children' => $entries];
    }

    /**
     * @param string $value
     * @param array<string, mixed> $more
     *
     * @return array<string, mixed>
     */
    private static function term(string $value, array $more = []): array
    {
        return ['type' => 'definition_term', 'children' => [['type' => 'text', 'value' => $value]]] + $more;
    }

    /**
     * @param string $value
     * @param array<string, mixed> ...$more
     *
     * @return array<string, mixed>
     */
    private static function description(string $value, array ...$more): array
    {
        $paragraph = ['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => $value]]];

        return ['type' => 'definition_description', 'children' => [$paragraph, ...$more]];
    }
}
