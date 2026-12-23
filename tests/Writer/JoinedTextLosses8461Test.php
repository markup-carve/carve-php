<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * carve#8461, carve#8463 (C2-A-040, C2-I-023, C2-W-117, C2-W-151): each text of a run that reads back as one text
 * reports its own change.
 */
final class JoinedTextLosses8461Test extends TestCase
{
    /**
     * @return array<string, array{string, string, list<string>}>
     */
    public static function cases(): array
    {
        return [
            'lazy comment behind a trimmed line' => [
                '[{"type":"line_block","children":[{"type":"line","children":[{"type":"text","value":"a\\r\\nb"},{'
                . '"type":"text","value":" c\\r "},{"type":"comment","form":"line","value":"note"}]}]}]',
                "::: |\na\r\nb c\r\n:::\n",
                [
                    'field /children/0/children/0/children/0/value',
                    'field /children/0/children/0/children/1/value',
                    'structure /children/0/children/0/children/2',
                ],
            ],
            'rejected inline source before a comment' => [
                '[{"type":"paragraph","children":[{"type":"text","value":" a"},{"type":"text","value":" b "},{"t'
                . 'ype":"inline_extension","name":"ex.empty","version":"1","children":[],"fallback":[],"source":{"'
                . 'form":"inline","name":"empty","body":"x\\n\\ny"}},{"type":"comment","form":"line","value":"note"}'
                . ']}]',
                " a b  %% note\n",
                [
                    'field /children/0/children/0/value',
                    'field /children/0/children/1/value',
                    'structure /children/0/children/2',
                ],
            ],
            'fallback break before attributes' => [
                '[{"type":"paragraph","children":[{"type":"text","value":" a"},{"type":"text","value":" b\\r"},{"'
                . 'type":"inline_extension","name":"ex.empty","version":"1","children":[],"fallback":[{"type":"sof'
                . 't_break"}],"attrs":{"classes":["x"]}}]}]',
                " a b\r\n{.x}\n",
                [
                    'field /children/0/children/0/value',
                    'field /children/0/children/1/value',
                    'structure /children/0/children/2',
                ],
            ],
            'block comment in a paragraph' => [
                '[{"type":"paragraph","children":[{"type":"text","value":" a"},{"type":"text","value":" b "},{"t'
                . 'ype":"comment","form":"block","value":"note"}]}]',
                " a b  %% note\n",
                [
                    'field /children/0/children/0/value',
                    'field /children/0/children/1/value',
                ],
            ],
            'fallback comment before attributes' => [
                '[{"type":"paragraph","children":[{"type":"text","value":" a"},{"type":"text","value":" b "},{"t'
                . 'ype":"inline_extension","name":"ex.empty","version":"1","children":[],"fallback":[{"type":"comm'
                . 'ent","form":"line","value":"note"}],"attrs":{"classes":["x"]}}]}]',
                " a b %% note{.x}\n",
                [
                    'field /children/0/children/0/value',
                    'field /children/0/children/1/value',
                    'structure /children/0/children/2',
                    'field /children/0/children/2/fallback/0/value',
                ],
            ],
            'empty citation at the opening edge' => [
                '[{"type":"paragraph","children":[{"type":"citation_group","raw":"","children":[]},{"type":"text'
                . '","value":" "},{"type":"text","value":" b"}]}]',
                "  b\n",
                [
                    'structure /children/0/children/0',
                    'field /children/0/children/1/value',
                    'field /children/0/children/2/value',
                ],
            ],
            'empty citation before a line feed' => [
                '[{"type":"paragraph","children":[{"type":"text","value":" a"},{"type":"text","value":" b\\r"},{"'
                . 'type":"citation_group","raw":"","children":[]}]}]',
                " a b\r\n",
                [
                    'field /children/0/children/0/value',
                    'field /children/0/children/1/value',
                    'structure /children/0/children/2',
                ],
            ],
            'empty abbreviation in small caps' => [
                '[{"type":"paragraph","children":[{"type":"text","value":" a"},{"type":"text","value":" b\\r"},{"'
                . 'type":"small_caps","children":[{"type":"abbreviation","key":"","namespace":"abbr"}]}]}]',
                " a b\r\n",
                [
                    'field /children/0/children/0/value',
                    'field /children/0/children/1/value',
                    'structure /children/0/children/2',
                    'structure /children/0/children/2/children/0',
                ],
            ],
            'direction beside a text' => [
                '[{"type":"paragraph","children":[{"type":"text","value":" a"},{"type":"text","value":" b\\r"},{"'
                . 'type":"text","value":" ","dir":"rtl"}]}]',
                " a b\r\n",
                [
                    'field /children/0/children/0/value',
                    'field /children/0/children/1/value',
                    'field /children/0/children/2/dir',
                ],
            ],
            'comment in a ruby base' => [
                '[{"type":"paragraph","children":[{"type":"text","value":" a"},{"type":"text","value":" b "},{"t'
                . 'ype":"ruby","pairs":[{"type":"ruby_pair","base":[{"type":"comment","form":"line","value":"note"'
                . '}],"annotation":[{"type":"text","value":"x"}]}]}]}]',
                " a b  %% note(x)\n",
                [
                    'field /children/0/children/0/value',
                    'field /children/0/children/1/value',
                    'structure /children/0/children/2',
                    'field /children/0/children/2/pairs/0/base/0/value',
                    'field /children/0/children/2/pairs/0/annotation/0/value',
                ],
            ],
            'direction and a soft break' => [
                '[{"type":"paragraph","children":[{"type":"text","value":" a"},{"type":"text","value":" b\\r"},{"'
                . 'type":"text","value":" ","dir":"rtl"},{"type":"soft_break"},{"type":"text","value":"x"}]}]',
                " a b\r\nx\n",
                [
                    'field /children/0/children/0/value',
                    'field /children/0/children/1/value',
                    'field /children/0/children/2/dir',
                ],
            ],
            'small caps with a soft break behind blanks' => [
                '[{"type":"paragraph","children":[{"type":"text","value":" a"},{"type":"text","value":" b\\r"},{"'
                . 'type":"small_caps","children":[{"type":"text","value":" ","dir":"rtl"},{"type":"soft_break"},{"'
                . 'type":"text","value":"x"}]}]}]',
                " a b\r\nx\n",
                [
                    'field /children/0/children/0/value',
                    'field /children/0/children/1/value',
                    'structure /children/0/children/2',
                    'field /children/0/children/2/children/0/dir',
                ],
            ],
            'citation that spells a comment' => [
                '[{"type":"paragraph","children":[{"type":"text","value":" a"},{"type":"text","value":" b "},{"t'
                . 'ype":"citation_group","raw":"%% hi","children":[]}]}]',
                " a b %% hi\n",
                [
                    'field /children/0/children/0/value',
                    'field /children/0/children/1/value',
                    'structure /children/0/children/2',
                ],
            ],
            'rejected source with a break in small caps' => [
                '[{"type":"paragraph","children":[{"type":"text","value":" a"},{"type":"text","value":" b\\r"},{"'
                . 'type":"inline_extension","name":"ex.empty","version":"1","children":[],"fallback":[{"type":"sma'
                . 'll_caps","children":[{"type":"soft_break"},{"type":"text","value":"x"}]}],"source":{"form":"inl'
                . 'ine","name":"empty","body":"x\\n\\ny"}}]}]',
                " a b\r\nx\n",
                [
                    'field /children/0/children/0/value',
                    'field /children/0/children/1/value',
                    'structure /children/0/children/2',
                    'structure /children/0/children/2/fallback/0',
                ],
            ],
            'ruby text that spells a comment' => [
                '[{"type":"paragraph","children":[{"type":"text","value":" a"},{"type":"text","value":" b "},{"t'
                . 'ype":"ruby","pairs":[{"type":"ruby_pair","base":[{"type":"text","value":"%% hi"}],"annotation":'
                . '[{"type":"text","value":"y"}]}]}]}]',
                " a b %% hi(y)\n",
                [
                    'field /children/0/children/0/value',
                    'field /children/0/children/1/value',
                    'structure /children/0/children/2',
                    'field /children/0/children/2/pairs/0/base/0/value',
                    'field /children/0/children/2/pairs/0/annotation/0/value',
                ],
            ],
            'comment that ends in a line feed' => [
                '[{"type":"paragraph","children":[{"type":"text","value":"A"},{"type":"comment","form":"line","v'
                . 'alue":"hi\\n"},{"type":"text","value":" "},{"type":"text","value":" "},{"type":"text","value":" '
                . 'b"}]}]',
                "A %% hi    b\n",
                [
                    'field /children/0/children/1/value',
                    'field /children/0/children/2/value',
                    'field /children/0/children/3/value',
                    'field /children/0/children/4/value',
                ],
            ],
            'texts behind a comment' => [
                '[{"type":"paragraph","children":[{"type":"text","value":"a"},{"type":"comment","form":"line","v'
                . 'alue":"note"},{"type":"text","value":"x"},{"type":"text","value":" y"},{"type":"text","value":"'
                . '\\nd"}]}]',
                "a %% notex y\nd\n",
                [
                    'field /children/0/children/1/value',
                    'field /children/0/children/2/value',
                    'field /children/0/children/3/value',
                    'field /children/0/children/4/value',
                ],
            ],
            'texts behind a comment in small caps' => [
                '[{"type":"paragraph","children":[{"type":"text","value":"a"},{"type":"small_caps","children":[{'
                . '"type":"text","value":"foo"},{"type":"comment","form":"line","value":"hi"}]},{"type":"text","va'
                . 'lue":"x"},{"type":"text","value":" y"},{"type":"text","value":"\\nz"}]}]',
                "afoo %% hix y\nz\n",
                [
                    'structure /children/0/children/1',
                    'field /children/0/children/1/children/1/value',
                    'field /children/0/children/2/value',
                    'field /children/0/children/3/value',
                    'field /children/0/children/4/value',
                ],
            ],
            'second comment opener in a comment' => [
                '[{"type":"paragraph","children":[{"type":"text","value":"a"},{"type":"comment","form":"line","v'
                . 'alue":"hi\\n%% next"},{"type":"text","value":"x"},{"type":"text","value":" y"},{"type":"soft_bre'
                . 'ak"},{"type":"text","value":"z"}]}]',
                "a %% hi %% nextx y\nz\n",
                [
                    'field /children/0/children/1/value',
                    'field /children/0/children/2/value',
                    'field /children/0/children/3/value',
                ],
            ],
            'comment opener across citations' => [
                '[{"type":"paragraph","children":[{"type":"text","value":" a"},{"type":"text","value":" b "},{"t'
                . 'ype":"citation_group","raw":"%","children":[]},{"type":"citation_group","raw":"% hi","children"'
                . ':[]}]}]',
                " a b %% hi\n",
                [
                    'field /children/0/children/0/value',
                    'field /children/0/children/1/value',
                    'structure /children/0/children/2',
                    'structure /children/0/children/3',
                ],
            ],
            'two comments in strong' => [
                '[{"type":"paragraph","children":[{"type":"strong","children":[{"type":"comment","form":"line","'
                . 'value":"hi"},{"type":"comment","form":"line","value":"hi"},{"type":"text","value":"x"},{"type":'
                . '"text","value":" y"},{"type":"soft_break"},{"type":"text","value":"z"}]}]}]',
                "{* %% hi %% hix y\nz*}\n",
                [
                    'field /children/0/children/0/children/0/value',
                    'structure /children/0/children/0/children/1',
                    'field /children/0/children/0/children/2/value',
                    'field /children/0/children/0/children/3/value',
                ],
            ],
            'comment in a heading' => [
                '[{"type":"heading","level":1,"children":[{"type":"comment","form":"line","value":"`a\\nb %% c`"}'
                . ',{"type":"text","value":"x"},{"type":"text","value":" y"}]}]',
                "= %% `a b %% c`x y\n",
                [
                    'field /children/0/children/0/value',
                    'field /children/0/children/1/value',
                    'field /children/0/children/2/value',
                ],
            ],
            'soft break in small caps' => [
                '[{"type":"paragraph","children":[{"type":"text","value":" a"},{"type":"text","value":" b "},{"t'
                . 'ype":"small_caps","children":[{"type":"soft_break"},{"type":"text","value":"z"}]}]}]',
                " a b \nz\n",
                [
                    'field /children/0/children/0/value',
                    'field /children/0/children/1/value',
                    'structure /children/0/children/2',
                ],
            ],
            'blanks trimmed at the end' => [
                '[{"type":"paragraph","children":[{"type":"text","value":" a"},{"type":"text","value":" b "}]}]',
                " a b\n",
                [
                    'field /children/0/children/0/value',
                ],
            ],
            'soft break behind empty small caps' => [
                '[{"type":"paragraph","children":[{"type":"text","value":" a"},{"type":"text","value":" b "},{"t'
                . 'ype":"small_caps","children":[]},{"type":"soft_break"},{"type":"text","value":"z"}]}]',
                " a b \nz\n",
                [
                    'field /children/0/children/0/value',
                    'field /children/0/children/1/value',
                    'structure /children/0/children/2',
                ],
            ],
            'line feed in small caps' => [
                '[{"type":"paragraph","children":[{"type":"text","value":" a"},{"type":"text","value":" b "},{"t'
                . 'ype":"small_caps","children":[{"type":"text","value":" \\nz"}]}]}]',
                " a b  \nz\n",
                [
                    'field /children/0/children/0/value',
                    'field /children/0/children/1/value',
                    'structure /children/0/children/2',
                    'field /children/0/children/2/children/0/value',
                ],
            ],
            'soft break before a comment' => [
                '[{"type":"paragraph","children":[{"type":"text","value":" a"},{"type":"text","value":" b "},{"t'
                . 'ype":"soft_break"},{"type":"comment","form":"line","value":"hi"}]}]',
                " a b\n%% hi\n",
                [
                    'field /children/0/children/0/value',
                ],
            ],
            'direction before a soft break' => [
                '[{"type":"paragraph","children":[{"type":"text","value":" a"},{"type":"text","value":" b "},{"t'
                . 'ype":"text","value":" ","dir":"rtl"},{"type":"soft_break"},{"type":"text","value":"z"}]}]',
                " a b \nz\n",
                [
                    'field /children/0/children/0/value',
                    'field /children/0/children/1/value',
                    'field /children/0/children/2/dir',
                ],
            ],
            'line feed behind empty small caps' => [
                '[{"type":"paragraph","children":[{"type":"text","value":" a"},{"type":"text","value":" b "},{"t'
                . 'ype":"small_caps","children":[]},{"type":"text","value":"\\nz"}]}]',
                " a b \nz\n",
                [
                    'field /children/0/children/0/value',
                    'field /children/0/children/1/value',
                    'structure /children/0/children/2',
                    'field /children/0/children/3/value',
                ],
            ],
            'empty small caps at the end' => [
                '[{"type":"paragraph","children":[{"type":"text","value":" a"},{"type":"text","value":" b "},{"t'
                . 'ype":"small_caps","children":[]}]}]',
                " a b \n",
                [
                    'field /children/0/children/0/value',
                    'field /children/0/children/1/value',
                    'structure /children/0/children/2',
                ],
            ],
            'small caps with a break in a line block' => [
                '[{"type":"line_block","children":[{"type":"line","children":[{"type":"text","value":"a\\r\\nb"},{'
                . '"type":"text","value":" c "},{"type":"small_caps","children":[{"type":"soft_break"}]},{"type":"'
                . 'text","value":"z"}]}]}]',
                "::: |\na\r\nb c \nz\n:::\n",
                [
                    'field /children/0/children/0/children/0/value',
                    'field /children/0/children/0/children/1/value',
                    'structure /children/0/children/0/children/2',
                    'structure /children/0/children/0/children/2/children/0',
                ],
            ],
            'texts behind a comment alone in small caps' => [
                '[{"type":"paragraph","children":[{"type":"small_caps","children":[{"type":"comment","form":"lin'
                . 'e","value":"note"},{"type":"text","value":"xy\\nz"}]}]}]',
                "%% notexy\nz\n",
                [
                    'structure /children/0/children/0',
                    'field /children/0/children/0/children/0/value',
                    'field /children/0/children/0/children/1/value',
                ],
            ],
        ];
    }

    /**
     * @param string $children
     * @param string $source
     * @param list<string> $losses
     */
    #[DataProvider('cases')]
    public function testEachChangedTextIsReported(string $children, string $source, array $losses): void
    {
        $tree = ['type' => 'document', 'astVersion' => '3.0', 'children' => json_decode($children, true, 512, JSON_THROW_ON_ERROR)];
        if (str_contains($children, 'ex.empty')) {
            $tree['extensions'] = [['name' => 'ex.empty', 'version' => '1', 'required' => false, 'slots' => []]];
        }
        $result = Writer::writeWithDiagnostics($tree, null, ['extensions' => ['carve.tabs']]);

        self::assertSame($source, $result->source);
        self::assertSame($losses, array_map(
            static fn (Diagnostic $d): string => str_replace('-unspellable', '', $d->code->value) . ' ' . $d->path,
            $result->diagnostics,
        ));
    }

    /**
     * A text that keeps its value beside one that changed has no loss.
     */
    public function testAnUnchangedTextHasNoLoss(): void
    {
        $code = ['type' => 'code', 'value' => 'c'];
        $comment = ['type' => 'comment', 'form' => 'braced', 'value' => 'n'];
        $lost = ['/children/0/children/0/value'];

        self::assertSame($lost, self::paths([...self::texts(' a', ' b ', 'c')]));
        self::assertSame($lost, self::paths([...self::texts("  \r", '  ', 'a ')]));
        self::assertSame($lost, self::paths([...self::texts("\t \r", ' '), $code, ...self::texts(' ', ' d')]));
        self::assertSame($lost, self::paths([...self::texts(' a', "\t"), $comment]));
        self::assertSame([...$lost, '/children/0/children/2/value'], self::paths(self::texts(' ', "\r", "\r")));
    }

    /**
     * C2-I-023: a line comment takes the texts behind it however the writer spells them and whatever stands between.
     */
    public function testEachTextInALineCommentIsReported(): void
    {
        $note = ['type' => 'comment', 'form' => 'line', 'value' => 'hi'];
        $code = ['type' => 'code', 'value' => 'k'];
        $value = static fn (int ...$at): array => array_map(
            static fn (int $i): string => "/children/0/children/$i/value",
            array_values($at),
        );

        self::assertSame($value(1, 2, 3), self::paths([...self::texts('a'), $note, ...self::texts(' x', ' %% hi')]));
        self::assertSame($value(1, 2, 3), self::paths([...self::texts('a'), ['value' => ''] + $note, ...self::texts('  x', ' y')]));
        self::assertSame(['/children/0/children/0', ...$value(1, 2)], self::paths([$note, ...self::texts('x', ' y')]));
        self::assertSame(
            [...$value(1), '/children/0/children/2', ...$value(3, 4)],
            self::paths([...self::texts('a'), $note, $code, ...self::texts('x', ' y ')]),
        );
        $children = [...self::texts('a'), $note, ...self::texts('x', ' y'), ['type' => 'soft_break'], ...self::texts('z')];
        self::assertContains(
            '/children/0/children/0/children/2/value',
            self::paths([['type' => 'inline_extension', 'name' => 'a', 'children' => $children]]),
        );
    }

    /**
     * A text that a list marker lost stays a lost node beside a block that is left out.
     */
    public function testATextLostWithoutACommentStaysALostNode(): void
    {
        $tree = Carve::parse("- \r");
        $lost = Writer::writeWithDiagnostics($tree)->diagnostics[0];
        $result = Writer::writeWithDiagnostics($tree->withChildren([...$tree->children, new Paragraph([])]));

        self::assertSame('structure-unspellable', $lost->code->value);
        self::assertContains([$lost->code->value, $lost->path], array_map(
            static fn (Diagnostic $d): array => [$d->code->value, $d->path],
            $result->diagnostics,
        ));
    }

    public function testALostNodeWithTheCharactersOfTheNextTextIsNotThatText(): void
    {
        $group = ['type' => 'citation_group', 'raw' => 'b', 'children' => []];

        self::assertSame(['/children/0/children/0'], self::paths([$group, ...self::texts(' b')]));
        $note = ['type' => 'comment', 'form' => 'line', 'value' => 'hi'];
        self::assertSame(
            ['/children/0/children/1/value', '/children/0/children/2'],
            self::paths([...self::texts('a'), $note, ['raw' => "xy\n"] + $group, ...self::texts('x', 'y')]),
        );
    }

    public function testAnUnchangedTextBesideALostNodeHasNoLoss(): void
    {
        $code = ['type' => 'code', 'value' => 'k'];
        $group = ['type' => 'citation_group', 'raw' => 'x', 'children' => []];
        $braced = ['type' => 'comment', 'form' => 'braced', 'value' => 'k '];
        $line = ['type' => 'comment', 'form' => 'line', 'value' => 'hi'];
        $pair = ['type' => 'ruby_pair', 'base' => self::texts('x', 'y'), 'annotation' => self::texts('z')];

        self::assertSame(['/children/0/children/0'], self::paths([$group, $code, ...self::texts(' x')]));
        self::assertSame(['/children/0/children/0'], self::paths([$group, $code, ...self::texts('x', ' '), $code]));
        self::assertSame(
            ['/children/0/children/0/value'],
            self::paths([...self::texts(' '), ['type' => 'strong', 'children' => self::texts(' a')]]),
        );
        $blank = ['type' => 'strong', 'children' => self::texts(' ')];
        self::assertSame(['/children/0/children/0'], self::paths([$group, ...self::texts('x'), $blank]));
        self::assertSame(['/children/0/children/0/value'], self::paths([...self::texts(' a'), $braced, ...self::texts(' '), $code]));
        self::assertSame(
            [
                '/children/0/children/1/value',
                '/children/0/children/2',
                '/children/0/children/2/pairs/0/base/0/value',
                '/children/0/children/2/pairs/0/base/1/value',
                '/children/0/children/2/pairs/0/annotation/0/value',
                '/children/0/children/3/value',
            ],
            self::paths([...self::texts('a'), $line, ['type' => 'ruby', 'pairs' => [$pair]], ...self::texts(' foo')]),
        );
    }

    /**
     * C2-W-022: only a text keeps its blanks before small caps that start with a break.
     */
    public function testANonBreakingSpaceBeforeABreakInSmallCapsIsNoHardBreak(): void
    {
        $caps = ['type' => 'small_caps', 'children' => [['type' => 'soft_break'], ...self::texts('b')]];

        self::assertSame(
            ['/children/0/children/1', '/children/0/children/2'],
            self::paths([...self::texts('a'), ['type' => 'non_breaking_space'], $caps]),
        );
        $group = ['type' => 'citation_group', 'raw' => '', 'children' => []];
        self::assertContains('/children/0/children/2/value', self::paths([...self::texts('a'), $group, ...self::texts("\r"), $caps]));
    }

    /**
     * C2-A-228: the writer ignores an id, so the text joins its neighbors.
     */
    public function testATextWithAnIdJoins(): void
    {
        $break = ['type' => 'soft_break'];
        $id = ['id' => 'n1'] + self::texts(' ')[0];

        self::assertSame(['/children/0/children/0/value'], self::paths([...self::texts(' a', ' b '), $id, $break, ...self::texts('z')]));
    }

    /**
     * A break in a table cell is written as a blank, which is not that of the next text.
     */
    #[TestWith(['soft_break', ' '])]
    #[TestWith(['soft_break', "\t"])]
    #[TestWith(['hard_break', ' '])]
    public function testABlankBehindABreakInACellHasNoLoss(string $break, string $blank): void
    {
        $strong = ['type' => 'strong', 'children' => self::texts('a')];
        $content = [$strong, ['type' => $break], ...self::texts($blank), ['type' => 'code', 'value' => 'k']];
        $cell = ['type' => 'table_cell', 'header' => false, 'children' => [['type' => 'cell_paragraph', 'children' => $content]]];
        $body = ['type' => 'table_body', 'children' => [['type' => 'table_row', 'children' => [$cell]]]];
        $table = ['type' => 'table', 'columns' => [['type' => 'table_column']], 'children' => [$body]];
        $result = Writer::writeWithDiagnostics(['type' => 'document', 'astVersion' => '3.0', 'children' => [$table]]);
        $paths = array_column($result->diagnostics, 'path');

        self::assertSame([str_repeat('/children/0', 5) . '/children/1'], $paths);
    }

    public function testABlockSnippetDoesNotMakeItsSiblingsInline(): void
    {
        $tree = Carve::parse("{{ \$s }}\n");
        $paragraphs = [new Paragraph([new Text('foo ')]), new Paragraph([new Text(' a')])];
        $result = Writer::writeWithDiagnostics($tree->withChildren([...$tree->children, ...$paragraphs]));

        self::assertSame("{{ \$s }}\n\nfoo\n\n a\n", $result->source);
        self::assertSame(['/children/2/children/0/value'], array_column($result->diagnostics, 'path'));
    }

    /**
     * C2-W-076: a block behind an empty fallback would belong to the node before it.
     */
    public function testTheAttributesOfAnEmptyFallbackAreLeftOut(): void
    {
        $extension = [
            'type' => 'inline_extension',
            'name' => 'ex.empty',
            'version' => '1',
            'children' => [],
            'fallback' => [],
            'attrs' => ['classes' => ['x']],
        ];
        $tree = [
            'type' => 'document',
            'astVersion' => '3.0',
            'extensions' => [['name' => 'ex.empty', 'version' => '1', 'required' => false, 'slots' => []]],
            'children' => [['type' => 'paragraph', 'children' => [['type' => 'code', 'value' => 'k'], $extension]]],
        ];
        $result = Writer::writeWithDiagnostics($tree);

        self::assertSame("`k`\n", $result->source);
        self::assertSame(['/children/0/children/1'], array_map(static fn (Diagnostic $d): ?string => $d->path, $result->diagnostics));
    }

    /**
     * @return list<array<string, string>>
     */
    private static function texts(string ...$values): array
    {
        return array_map(static fn (string $value): array => ['type' => 'text', 'value' => $value], array_values($values));
    }

    /**
     * @param list<array<string, mixed>> $children
     *
     * @return array<string|null>
     */
    private static function paths(array $children): array
    {
        $tree = ['type' => 'document', 'astVersion' => '3.0', 'children' => [['type' => 'paragraph', 'children' => $children]]];

        return array_map(static fn (Diagnostic $d): ?string => $d->path, Writer::writeWithDiagnostics($tree)->diagnostics);
    }
}
