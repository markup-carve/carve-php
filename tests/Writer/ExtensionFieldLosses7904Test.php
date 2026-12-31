<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Extension\Name;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Test\Support\UnusedExtensionList;
use MarkupCarve\Carve\Writer\NodeRead;
use MarkupCarve\Carve\Writer\WriteResult;
use MarkupCarve\Carve\Writer\WriterInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * C2-X-023, C2-W-117, C2-W-050: a field that Carve cannot spell is lost alone, at its own path. No value of an attribute
 * block, on any node, changes how the rest of the source reads.
 */
final class ExtensionFieldLosses7904Test extends TestCase
{
    /**
     * @var array<string, array{array<string, string>, string, string}> The source record, the text before the attribute block
     * and the text behind it.
     */
    private const FORMS = [
        'div' => [['form' => 'div', 'name' => 'foo', 'body' => "q\n"], '', "::: foo\nq\n:::\n"],
        'fence' => [['form' => 'fence', 'name' => 'foo', 'body' => "q\n"], '', "```foo\nq\n```\n"],
        'leaf' => [['form' => 'leaf', 'name' => 'foo', 'body' => 'q'], '::foo[q]', "\n"],
        'inline' => [['form' => 'inline', 'name' => 'foo', 'body' => 'q'], 'a :foo[q]', " b\n"],
    ];

    /**
     * @return iterable<string, array{array<string, mixed>, string, list<string>}>
     */
    public static function fields(): iterable
    {
        $title = ['title' => [['type' => 'text', 'value' => 'm']]];

        yield 'metadata' => [['metadata' => $title], '', ['metadata']];
        yield 'direction' => [['dir' => 'rtl'], '', ['dir']];
        yield 'language with a blank' => [['lang' => 'a b'], '', ['lang']];
        yield 'language with a brace' => [['lang' => 'x}', 'attrs' => ['id' => 'i']], '{#i}', ['lang']];
        yield 'language with a line feed' => [['lang' => "de\n"], '', ['lang']];
        yield 'id with a line feed' => [['attrs' => ['id' => "i\nj"]], '{id="i j"}', ['attrs']];
        yield 'class with a line feed' => [['attrs' => ['classes' => ["c\nd"]]], '{class="c d"}', ['attrs']];
        yield 'class with a blank and a value with a line feed' => [
            ['attrs' => ['classes' => ['a b'], 'keyValues' => [['k', "a\nb"]]]], '{class="a b" k="a b"}', ['attrs'],
        ];

        yield 'all, in one order' => [
            ['metadata' => $title, 'dir' => 'rtl', 'lang' => 'a b', 'attrs' => ['classes' => ['a b']]],
            '{class="a b"}',
            ['attrs', 'lang', 'dir', 'metadata'],
        ];

        yield 'values that need quotes' => [
            ['lang' => 'de', 'attrs' => ['id' => 'a}b', 'classes' => ['a.b', '{'], 'keyValues' => [['k', '"\\|=']]]],
            '{id="a}b" class="a.b" class="{" :de k="\\"\\\\|="}',
            [],
        ];
    }

    /**
     * @param array<string, mixed> $fields
     * @param string $block
     * @param list<string> $lost
     */
    #[DataProvider('fields')]
    public function testAnExtensionLosesAFieldAlone(array $fields, string $block, array $lost): void
    {
        foreach (self::FORMS as $form => [$source, $before, $behind]) {
            $line = $block !== '' && $before === '' ? $block . "\n" : $block;
            $path = $form === 'inline' ? '/children/0/children/1' : '/children/0';
            $this->assertWritten(
                $before . $line . $behind,
                array_map(static fn (string $field): string => "field-unspellable $path/$field", $lost),
                $this->extension($source, $fields),
            );
        }
    }

    /**
     * @param array<string, string> $source
     * @param string $written
     */
    #[TestWith([['form' => 'div', 'name' => 'foo', 'body' => "q\n", 'groupLabel' => 'a]b'], "f\n"])]
    #[TestWith([['form' => 'fence', 'name' => 'foo', 'body' => "q\n", 'groupLabel' => 'a]b'], "f\n"])]
    #[TestWith([['form' => 'fence', 'name' => 'foo', 'body' => "q\n", 'title' => "a\nb"], "f\n"])]
    #[TestWith([['form' => 'inline', 'name' => 'foo', 'body' => 'q', 'title' => 'T'], "a f b\n"])]
    #[TestWith([['form' => 'inline', 'name' => 'foo', 'body' => 'q', 'groupLabel' => 'g'], "a f b\n"])]
    public function testAnOpenerThatDoesNotReadBackGivesTheFallback(array $source, string $written): void
    {
        $isInline = $source['form'] === 'inline';
        $text = ['type' => 'text', 'value' => 'f'];
        $fallback = $isInline ? [$text] : [['type' => 'paragraph', 'children' => [$text]]];
        // The loss of the extension covers that of its direction.
        $this->assertWritten(
            $written,
            ['structure-unspellable ' . ($isInline ? '/children/0/children/1' : '/children/0')],
            $this->extension($source, ['fallback' => $fallback, 'dir' => 'rtl']),
        );
    }

    public function testTheBodyOfAnEmptyDivMayBeOneLine(): void
    {
        $this->assertWritten("::: foo\n\n:::\n", [], $this->extension(['form' => 'div', 'name' => 'foo', 'body' => "\n"], []));
    }

    public function testTheClassOfAnExtensionBehindAnotherOneIsReported(): void
    {
        $source = self::FORMS['inline'][0];
        $inline = fn (array $fields): array => $this->node($source, $fields);
        $this->assertWritten(
            ":foo[q]\n:foo[q]{class=\"a b\"}\n",
            ['field-unspellable /children/0/children/2/attrs', 'field-unspellable /children/0/children/2/dir'],
            [

                'type' => 'paragraph',
                'children' => [
                    $inline([]), ['type' => 'soft_break'], $inline(['attrs' => ['classes' => ['a b']], 'dir' => 'rtl']),
                ],
            ],
        );
    }

    public function testAFallbackThatIsNotWrittenHasNoReport(): void
    {
        $fallback = [['type' => 'paragraph', 'lang' => 'a b', 'children' => [['type' => 'text', 'value' => 'f']]]];
        $this->assertWritten("::: foo\nq\n:::\n", [], $this->extension(self::FORMS['div'][0], ['fallback' => $fallback]));
        $lost = ['form' => 'fence', 'name' => 'foo', 'body' => 'q'];
        $this->assertWritten(
            "f\n",
            ['structure-unspellable /children/0', 'field-unspellable /children/0/fallback/0/lang'],
            $this->extension($lost, ['fallback' => $fallback]),
        );
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function coreNodes(): iterable
    {
        $text = [['type' => 'text', 'value' => 'q']];
        $paragraph = ['type' => 'paragraph', 'children' => $text];

        yield 'paragraph' => [$paragraph, "%s\nq\n", '/children/0'];
        yield 'heading' => [['type' => 'heading', 'level' => 1, 'children' => $text], "%s\n= q\n", '/children/0'];
        yield 'code block' => [['type' => 'code_block', 'syntax' => 'foo', 'value' => "q\n"], "%s\n```foo\nq\n```\n", '/children/0'];
        yield 'div' => [['type' => 'div', 'children' => [$paragraph]], "%s\n:::\nq\n:::\n", '/children/0'];
        yield 'quote' => [['type' => 'block_quote', 'children' => [$paragraph]], "%s\n> q\n", '/children/0'];

        foreach (['strong' => '*q*', 'span' => '[q]', 'inline_extension' => ':foo[q]'] as $type => $written) {
            $node = ['type' => $type, 'children' => $text] + ($type === 'inline_extension' ? ['name' => 'foo'] : []);

            yield $type => [$node, "a $written%s b\n", '/children/0/children/1'];
        }

        yield 'code' => [['type' => 'code', 'value' => 'q'], "a `q`%s b\n", '/children/0/children/1'];
    }

    /**
     * @param array<string, mixed> $node
     * @param string $written
     * @param string $path
     */
    #[DataProvider('coreNodes')]
    public function testACoreNodeKeepsItsPlace(array $node, string $written, string $path): void
    {
        $isInline = str_contains($path, '/children/1');
        $place = static fn (array $fields): array => $isInline ? [

            'type' => 'paragraph',
            'children' => [
                ['type' => 'text', 'value' => 'a '], $node + $fields, ['type' => 'text', 'value' => ' b'],
            ],
        ] : $node + $fields;
        foreach (['x}', 'a b', "a\nb", 'a|b', 'a.b', '{'] as $language) {
            $this->assertWritten(
                sprintf($written, '{#i}'),
                ["field-unspellable $path/lang"],
                $place(['lang' => $language, 'attrs' => ['id' => 'i']]),
            );
        }
        $this->assertWritten(
            sprintf($written, '{id="i j" class="c d"}'),
            ["field-unspellable $path/attrs"],
            $place(['attrs' => ['id' => "i\nj", 'classes' => ["c\nd"]]]),
        );
    }

    public function testATableCellACaptionAndATermKeepTheirPlace(): void
    {
        $text = [['type' => 'text', 'value' => 'q']];
        $paragraph = ['type' => 'paragraph', 'children' => $text];
        $cell = [

            'type' => 'table_cell',
            'header' => false,
            'lang' => 'x}',
            'attrs' => [
                'id' => "i\nj",
            ],
            'children' => [['type' => 'cell_paragraph', 'children' => $text]],
        ];
        $path = '/children/0/children/0/children/0/children/0';
        $this->assertWritten("|{id=\"i j\"} q |\n", ["field-unspellable $path/attrs", "field-unspellable $path/lang"], [
            'type' => 'table',
            'columns' => [['type' => 'table_column']],
            'children' => [['type' => 'table_body', 'children' => [['type' => 'table_row', 'children' => [$cell]]]]],
        ]);
        $this->assertWritten("```\nq\n```\n^ q\n", ['field-unspellable /children/0/caption/lang'], [
            'type' => 'code_block',
            'value' => "q\n",
            'caption' => ['type' => 'caption', 'lang' => 'x}', 'children' => [$paragraph]],
        ]);
        $this->assertWritten(":: q\n: q\n", ['field-unspellable /children/0/children/0/lang'], [

            'type' => 'definition_list',
            'children' => [
                ['type' => 'definition_term', 'lang' => 'x}', 'children' => $text],
                ['type' => 'definition_description', 'children' => [$paragraph]],
            ],
        ]);
    }

    /**
     * C2-X-049: with its matcher, the source has to give an equal node.
     *
     * @param array{lang?: string, attrs?: array{id: string}} $fields
     */
    #[TestWith([['lang' => 'a b']])]
    #[TestWith([['attrs' => ['id' => "i\nj"]]])]
    public function testARegisteredExtensionGivesItsFallback(array $fields): void
    {
        $options = new Options(extensions: [Name::Details]);
        $read = new NodeRead();
        $tree = Carve::parse("::: details\nq\n:::\n", $options, false);
        if (isset($fields['attrs'])) {
            $fields['attrs'] = new Attributes($fields['attrs']['id']);
        }
        $changed = $read->withChildren($tree, [$read->with($read->childList($tree)[0], $fields)]);
        $written = Carve::writeWithDiagnostics($changed, $options);
        $this->assertSame(["q\n", ['structure-unspellable /children/0']], [$written->source, $this->reports($written)]);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, string, list<string>}>
     */
    public static function unwrittenFields(): iterable
    {
        $bad = ['type' => 'paragraph', 'lang' => 'a b', 'children' => [['type' => 'text', 'value' => 'q']]];
        $value = ['type' => 'paragraph', 'attrs' => ['keyValues' => [['k', "a\nb"]]], 'children' => []];
        $caption = ['type' => 'caption', 'children' => [$bad]];
        $code = ['type' => 'code_block', 'value' => "q\n", 'caption' => $caption];
        $fence = "```foo\nq\n```\n";

        yield 'children' => ['div', ['children' => [$bad]], "::: foo\nq\n:::\n", []];
        yield 'a value in the fallback' => ['div', ['fallback' => [$value]], "::: foo\nq\n:::\n", []];
        yield 'a caption behind a div' => ['div', ['fallback' => [$code]], "::: foo\nq\n:::\n", []];
        yield 'a caption with a second block' => ['fence', ['fallback' => [$code, $bad]], $fence, []];
        yield 'a caption of a quote' => [
            'fence', ['fallback' => [['type' => 'block_quote', 'children' => [$bad], 'caption' => $caption]]], $fence, [],
        ];

        yield 'the caption of a claimed fence' => [
            'fence',
            ['fallback' => [$code]],
            $fence . "^ q\n",
            ['field-unspellable /children/0/fallback/0/caption/children/0/lang'],
        ];
    }

    /**
     * @param string $form
     * @param array<string, mixed> $fields
     * @param string $written
     * @param list<string> $reports
     */
    #[DataProvider('unwrittenFields')]
    public function testOnlyAWrittenFieldOfAnExtensionIsReported(string $form, array $fields, string $written, array $reports): void
    {
        $this->assertWritten($written, $reports, $this->node(self::FORMS[$form][0], $fields));
    }

    public function testTheContentOfAnUnqualifiedExtensionIsReported(): void
    {
        $strong = ['type' => 'strong', 'lang' => 'a b', 'children' => [['type' => 'text', 'value' => 'q']]];
        $source = ['form' => 'inline', 'name' => 'foo', 'body' => '*q*'];
        $this->assertWritten(
            ":foo[*q*]\n",
            ['field-unspellable /children/0/children/0/children/0/lang'],
            [
                'type' => 'paragraph',
                'children' => [['type' => 'inline_extension', 'name' => 'foo', 'children' => [$strong], 'source' => $source]],
            ],
        );
    }

    public function testTheValueOfASnippetDefinitionStaysOnItsLine(): void
    {
        $text = [['type' => 'text', 'value' => 'q']];
        $this->assertWritten(
            '{$n k="a b"}: q' . "\n",
            ['field-unspellable /children/0/attrs/keyValues/0/1'],
            ['type' => 'snippet_definition', 'name' => 'n', 'children' => $text, 'attrs' => ['keyValues' => [['k', "a\nb"]]]],
        );
    }

    public function testALostFieldHidesNoOtherLoss(): void
    {
        $text = [['type' => 'text', 'value' => 'q']];
        $this->assertWritten(
            "q\n\n{#i}\n%% q\n\nq\n",
            ['field-unspellable /children/0/lang', 'structure-unspellable /children/1'],
            ['type' => 'paragraph', 'lang' => 'a b', 'children' => $text],
            ['type' => 'comment', 'form' => 'line', 'value' => 'q', 'attrs' => ['id' => 'i']],
            ['type' => 'paragraph', 'children' => $text],
        );
    }

    /**
     * @param array<string, mixed> $fields
     * @param string $block
     * @param string $field
     */
    #[TestWith([['attrs' => ['id' => "i\nj"]], "{id=\"i j\"}\n", 'attrs'])]
    #[TestWith([['attrs' => ['classes' => ["c\nd"]]], "{class=\"c d\"}\n", 'attrs'])]
    #[TestWith([['lang' => 'x}'], '', 'lang'])]
    public function testABlockCommentKeepsItsPlace(array $fields, string $block, string $field): void
    {
        $this->assertWritten(
            $block . "%%%\nq\n%%%\n",
            ['field-unspellable /children/0/' . $field],
            ['type' => 'comment', 'form' => 'block', 'value' => 'q'] + $fields,
        );
    }

    public function testTheFieldsOfACoreNodeAreReportedInTheSameOrder(): void
    {
        $this->assertWritten(
            "{class=\"a b\"}\nq\n",
            ['field-unspellable /children/0/attrs', 'field-unspellable /children/0/dir'],
            [
                'type' => 'paragraph',
                'children' => [['type' => 'text', 'value' => 'q']],
                'attrs' => ['classes' => ['a b']],
                'dir' => 'rtl',
            ],
        );
    }

    /**
     * @param array<string, string> $source
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     */
    private function node(array $source, array $fields): array
    {
        return $fields + [
            'type' => $source['form'] === 'inline' ? 'inline_extension' : 'block_extension',
            'name' => 'x.y',
            'version' => '1',
            'children' => [],
            'fallback' => [],
            'source' => $source,
        ];
    }

    /**
     * @param array<string, string> $source
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     */
    private function extension(array $source, array $fields): array
    {
        $node = $this->node($source, $fields);

        return $source['form'] !== 'inline' ? $node : [
            'type' => 'paragraph',
            'children' => [
                ['type' => 'text', 'value' => 'a '], $node, ['type' => 'text', 'value' => ' b'],
            ],
        ];
    }

    /**
     * @param string $source
     * @param list<string> $reports
     * @param array<string, mixed> ...$blocks
     */
    private function assertWritten(string $source, array $reports, array ...$blocks): void
    {
        $written = Carve::writeWithDiagnostics((new WriterInput())->document([
            'type' => 'document',
            'astVersion' => '3.0',
            'extensions' => [['name' => 'x.y', 'version' => '1', 'required' => false, 'slots' => []]],
            'children' => $blocks,
        ]));
        $list = UnusedExtensionList::losses((string)json_encode($blocks), 'field-unspellable /extensions');
        $this->assertSame([$source, [...$list, ...$reports]], [$written->source, $this->reports($written)]);
    }

    /**
     * @return list<string>
     */
    private function reports(WriteResult $written): array
    {
        return array_map(
            static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path,
            $written->diagnostics,
        );
    }
}
