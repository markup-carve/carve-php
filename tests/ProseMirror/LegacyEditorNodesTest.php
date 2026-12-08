<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\ProseMirror;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\ProseMirror\ProseMirrorToCarve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Editor nodes the 0.1 bridge read and the 0.2 kit does not write: stock Tiptap `mention`, the 0.1 inline names and
 * text directly in a table cell (carve#7049, carve#7057). Ported from carve-php 0.1.18
 * `tests/TestCase/ProseMirror/AStockTiptapMentionIsNamedByItsIdTest.php` and carve-rs 0.1.14
 * `tests/prosemirror_bridge.rs`, `tests/prosemirror_literal_and_comment_text_is_child_content.rs` and
 * `tests/prosemirror_table_cells_follow_the_map.rs`.
 */
final class LegacyEditorNodesTest extends TestCase
{
    /**
     * @param array<string, mixed> $node
     *
     * @return array<string, mixed>
     */
    private static function paragraph(array $node): array
    {
        return ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'ping '], $node]]]];
    }

    /**
     * @return array<string, array{string, array<string, mixed>, string}>
     */
    public static function namedShapes(): array
    {
        return [
            'id with a null label' => ['mention', ['id' => 'alice', 'label' => null, 'mentionSuggestionChar' => '@'], "ping @alice\n"],
            'id and an equal label' => ['mention', ['id' => 'alice', 'label' => 'alice', 'mentionSuggestionChar' => '@'], "ping @alice\n"],
            'id and a different label' => ['mention', ['id' => 'u123', 'label' => 'Alice', 'mentionSuggestionChar' => '@'], "ping @u123\n"],
            'a null id and a label' => ['mention', ['id' => null, 'label' => 'Alice', 'mentionSuggestionChar' => '@'], "ping @Alice\n"],
            'id alone' => ['mention', ['id' => 'alice'], "ping @alice\n"],
            'label alone' => ['mention', ['label' => 'Alice'], "ping @Alice\n"],
            'an id that carries its sigil' => ['mention', ['id' => '@alice', 'label' => null], "ping @alice\n"],
            'a dotted id' => ['mention', ['id' => 'john.doe', 'label' => null], "ping @john.doe\n"],
            'the 0.1 kit name' => ['carveMention', ['id' => 'alice'], "ping @alice\n"],
            'a tag with a null label' => ['carveTag', ['id' => 'release', 'label' => null], "ping #release\n"],
            'a tag with a different label' => ['carveTag', ['id' => 'release', 'label' => 'Release'], "ping #release\n"],
            'a name with a space' => ['mention', ['id' => 'Lea Thompson', 'label' => null], "ping \\@Lea Thompson\n"],
            'a trailing dot' => ['mention', ['id' => 'a.', 'label' => null], "ping \\@a.\n"],
            'a tag name with a space' => ['carveTag', ['id' => 'big release', 'label' => null], "ping \\#big release\n"],
            'no name' => ['mention', ['id' => null, 'label' => null, 'mentionSuggestionChar' => '@'], "ping\n"],
            'a tag with no name' => ['carveTag', [], "ping\n"],
        ];
    }

    /**
     * @param string $type
     * @param array<string, mixed> $attrs
     * @param string $source
     */
    #[DataProvider('namedShapes')]
    public function testAMentionOrTagIsNamedByItsIdThenItsLabel(string $type, array $attrs, string $source): void
    {
        $this->assertSame($source, (new ProseMirrorToCarve())->convert(self::paragraph(['type' => $type, 'attrs' => $attrs])));
    }

    public function testTheStockMentionRendersAsAMention(): void
    {
        $source = (new ProseMirrorToCarve())->convert(self::paragraph(['type' => 'mention', 'attrs' => ['id' => 'alice']]));

        $this->assertSame('<p>ping <span class="mention"><strong>@alice</strong></span></p>', Carve::render($source));
    }

    public function testALabelTheNameDoesNotCarryIsReported(): void
    {
        $bridge = new ProseMirrorToCarve();
        $bridge->convert(self::paragraph([

            'type' => 'mention',
            'attrs' => [
                'id' => 'u123',
                'label' => 'Alice',
                'mentionSuggestionChar' => '@',
                'data-team' => 'core',
            ],
        ]));

        $this->assertSame(
            [
                ['path' => '/content/0/content/1', 'type' => 'mention', 'attribute' => 'label', 'value' => 'Alice'],
                ['path' => '/content/0/content/1', 'type' => 'mention', 'attribute' => 'data-team', 'value' => 'core'],
            ],
            $bridge->ignoredAttributes(),
        );
    }

    public function testAnIdTheGrammarRejectsBesideALabelWritesTheLabelAndReportsTheId(): void
    {
        $bridge = new ProseMirrorToCarve();
        $source = $bridge->convert(self::paragraph(['type' => 'mention', 'attrs' => ['id' => 'u 1', 'label' => 'Lea']]));

        $this->assertSame("ping \\@Lea\n", $source);
        $this->assertSame(
            [['path' => '/content/0/content/1', 'type' => 'mention', 'attribute' => 'id', 'value' => 'u 1']],
            $bridge->ignoredAttributes(),
        );
    }

    public function testBothLiteralAndCommentFormsReadBack(): void
    {
        $current = [
            ['type' => 'carveLiteral', 'content' => [['type' => 'text', 'text' => 'A B']]],
            ['type' => 'text', 'text' => ' and'],
            [
                'type' => 'carveCommentInline',
                'attrs' => ['block' => false, 'delimited' => false],
                'content' => [['type' => 'text', 'text' => 'note']],
            ],
        ];
        $legacy = [
            ['type' => 'carveLiteral', 'attrs' => ['content' => 'A B']],
            ['type' => 'text', 'text' => ' and'],
            ['type' => 'carveCommentInline', 'attrs' => ['block' => false, 'content' => 'note', 'delimited' => false]],
        ];
        foreach ([$current, $legacy] as $content) {
            $bridge = new ProseMirrorToCarve();
            $doc = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => $content]]];

            $this->assertSame("!`A B` and %% note\n", $bridge->convert($doc));
            $this->assertSame([], $bridge->ignoredAttributes());
        }
    }

    public function testADelimitedCommentKeepsItsBracedForm(): void
    {
        $doc = self::paragraph(['type' => 'carveCommentInline', 'attrs' => ['delimited' => true, 'content' => 'n']]);
        /** @var array{children: array{array{children: array<array<string, mixed>>}}} $tree */
        $tree = (new ProseMirrorToCarve())->savedTree($doc)['tree'];

        $this->assertSame(['type' => 'comment', 'form' => 'braced', 'value' => 'n'], $tree['children'][0]['children'][1]);
    }

    public function testTextDirectlyInACellReadsAsTheCellParagraph(): void
    {
        $doc = [

            'type' => 'doc',
            'content' => [
                [

                    'type' => 'table',
                    'content' => [
                        ['type' => 'tableRow', 'content' => [['type' => 'tableCell', 'content' => [['type' => 'text', 'text' => 'x']]]]],
                    ],
                ],
            ],
        ];
        $source = (new ProseMirrorToCarve())->convert($doc);

        $this->assertSame("| x |\n", $source);
        $this->assertSame("<table>\n  <tbody>\n    <tr><td>x</td></tr>\n  </tbody>\n</table>", Carve::render($source));
    }

    public function testTheEarlierCellShapeStillReads(): void
    {
        $cell = static fn (string $type, string $text): array => [

            'type' => $type,
            'attrs' => [
                'colspan' => 1,
                'rowspan' => 1,
            ],
            'content' => [
                ['type' => 'text', 'text' => $text],
            ],
        ];
        $doc = [

            'type' => 'doc',
            'content' => [
                [

                    'type' => 'table',
                    'content' => [
                        ['type' => 'tableRow', 'content' => [$cell('tableHeader', 'a'), $cell('tableHeader', 'b')]],
                        [

                            'type' => 'tableRow',
                            'content' => [
                                $cell('tableCell', 'x'),
                                [

                                    'type' => 'tableCell',
                                    'content' => [
                                        ['type' => 'text', 'text' => 'y'],
                                        ['type' => 'text', 'text' => 'b', 'marks' => [['type' => 'bold']]],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
        $bridge = new ProseMirrorToCarve();

        $this->assertSame("|= a |= b |\n| x | y{*b*} |\n", $bridge->convert($doc));
        $mark = '/children/0/children/1/children/0/children/1/children/0/children/1';
        $this->assertSame('/content/0/content/1/content/1/content/1/marks/0', $bridge->pointerFor($mark));
    }
}
