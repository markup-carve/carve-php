<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use Closure;
use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Enum\InlineExtensionForm;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Value\BlockExtensionSource;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Writer\Check\BlockSources;
use MarkupCarve\Carve\Writer\Check\Compare;
use MarkupCarve\Carve\Writer\Check\Node;
use MarkupCarve\Carve\Writer\Check\TreeSpell;
use MarkupCarve\Carve\Writer\Check\WriterState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-X-023: the source of an extension that is written is not reported, and its block stays, whatever is lost beside it.
 */
final class ExtensionBehindEmptyPair7898Test extends TestCase
{
    /**
     * @var string
     */
    private const DIV = '{"form":"div","name":"foo","body":"q\n"}';

    /**
     * @return iterable<string, array{string, string, list<string>}> The inline content in front, its text and its loss.
     */
    public static function fronts(): iterable
    {
        yield 'small caps' => ['{"type":"small_caps","children":[]}', '', ['structure-unspellable /0']];
        yield 'nested small caps' => [
            '{"type":"small_caps","children":[{"type":"small_caps","children":[]}]}',
            '',
            ['structure-unspellable /0', 'structure-unspellable /0/children/0'],
        ];

        yield 'a tab and small caps' => [
            '{"type":"text","value":"\t"},{"type":"small_caps","children":[]}',
            "  \t",
            ['field-unspellable /0/value', 'structure-unspellable /1'],
        ];
    }

    /**
     * @param string $inline
     * @param string $line
     * @param list<string> $lost
     */
    #[DataProvider('fronts')]
    public function testKeepsTheBlockOfTheNextItem(string $inline, string $line, array $lost): void
    {
        $front = '{"type":"paragraph","children":[' . $inline . ']}';
        $losses = static fn (string $path): array => array_map(
            static fn (string $loss): string => str_replace(' ', ' ' . $path . '/children', $loss),
            $lost,
        );
        $this->assertWritten(
            "- a\n\n{$line}\n- ::: foo\n  q\n  :::\n",
            ['field-unspellable /children/0/spacing', ...$losses('/children/0/children/0/children/1')],
            '{"type":"list","marker":{"kind":"bullet","char":"-"},"spacing":"tight","children":['
                . '{"type":"list_item","children":[' . self::text('a') . ',' . $front . ']},'
                . '{"type":"list_item","children":[' . self::extension(self::DIV) . ']}]}',
        );
        $this->assertWritten(
            ":: t\n: a\n\n{$line}\n: ::: foo\n  q\n  :::\n",
            $losses('/children/0/children/1/children/1'),
            '{"type":"definition_list","children":[{"type":"definition_term","children":[{"type":"text","value":"t"}]},'
                . '{"type":"definition_description","children":[' . self::text('a') . ',' . $front . ']},'
                . '{"type":"definition_description","children":[' . self::extension(self::DIV) . ']}]}',
        );
    }

    /**
     * @return iterable<string, array{string, string}> The extension, and its text.
     */
    public static function extensions(): iterable
    {
        yield 'a div' => [self::extension(self::DIV), "::: foo\nq\n:::\n"];
        yield 'a div with a title' => [
            self::extension('{"form":"div","name":"foo","body":"q\n","title":"T u"}'),
            "::: foo \"T u\"\nq\n:::\n",
        ];

        yield 'a div with a label' => [
            self::extension('{"form":"div","name":"foo","body":"q\n","groupLabel":"L"}'),
            "::: foo [L]\nq\n:::\n",
        ];

        yield 'an id' => [self::extension(self::DIV, ',"attrs":{"id":"i"}'), "{#i}\n::: foo\nq\n:::\n"];
        yield 'a language' => [self::extension(self::DIV, ',"lang":"fr"'), "{:fr}\n::: foo\nq\n:::\n"];
        yield 'a fence' => [self::extension('{"form":"fence","name":"foo","body":"q\n"}'), "```foo\nq\n```\n"];
        yield 'a div with hard breaks' => [
            self::extension('{"form":"div","name":"foo","body":"a %% c\nb\n"}', ',"attrs":{"classes":["hardbreaks"]}'),
            "{.hardbreaks}\n::: foo\na %% c\nb\n:::\n",
        ];

        yield 'a div whose fallback has a caption' => [
            self::extension(
                self::DIV,
                '',
                '{"type":"code_block","value":"q\n","caption":{"type":"caption","children":[' . self::text('c') . ']}}',
            ),
            "::: foo\nq\n:::\n",
        ];

        yield 'a fence with a longer fence in it' => [
            self::extension('{"form":"fence","name":"foo","body":"````\nx```\n"}'),
            "`````foo\n````\nx```\n`````\n",
        ];

        yield 'a leaf' => [self::extension('{"form":"leaf","name":"foo","body":"q"}'), "::foo[q]\n"];
    }

    #[DataProvider('extensions')]
    public function testReportsNoSourceThatIsWritten(string $extension, string $text): void
    {
        $front = '{"type":"paragraph","children":[{"type":"small_caps","children":[]}]}';
        $this->assertWritten("a\n\n\n\n" . $text, ['structure-unspellable /children/1/children/0'], self::text('a'), $front, $extension);
    }

    public function testStillWritesTheFallbackOfARefusedSource(): void
    {
        $front = '{"type":"paragraph","children":[{"type":"small_caps","children":[]}]}';
        $refused = self::extension('{"form":"div","name":"foo","body":"a\n\n\n\nb\n"}', '', self::text('f'));
        $this->assertWritten(
            "a\n\n\n\nf\n",
            ['structure-unspellable /children/1/children/0', 'structure-unspellable /children/2'],
            self::text('a'),
            $front,
            $refused,
        );
    }

    public function testComparesAFenceWhoseCaptionNeedsARepair(): void
    {
        $caption = '{"type":"caption","children":[' . self::text('*f*') . ']}';
        $fallback = '{"type":"code_block","value":"q\n","syntax":"foo","caption":' . $caption . '}';
        $this->assertWritten(
            "```foo\nq\n```\n^ \\*f*\n",
            [],
            self::extension('{"form":"fence","name":"foo","body":"q\n"}', '', $fallback),
        );
    }

    public function testReadsTheSourceBesideTheMatchersOfOtherExtensions(): void
    {
        $claims = new ExtensionDefinition(
            'other.claim',
            '1',
            [],
            matcher: new Matcher(BlockExtensionForm::Fence, 'foo'),
            transform: static function (Claim $claim): ?BlockExtension {
                $fence = $claim->typedNode();

                return $fence instanceof CodeBlock && $fence->lang === null ? new BlockExtension([], 'other.claim', [$fence], '1') : null;
            },
        );
        $front = '{"type":"paragraph","children":[{"type":"small_caps","children":[]}]}';
        $fence = self::extension('{"form":"fence","name":"foo","body":"q\n"}', ',"lang":"fr"');
        $div = self::extension('{"form":"div","name":"bar","body":"```foo\nq\n```\n"}');
        foreach (["{:fr}\n```foo\nq\n```\n" => $fence, "::: bar\n```foo\nq\n```\n:::\n" => $div] as $text => $extension) {
            $tree = self::tree(self::text('a'), $front, $extension);
            $written = Carve::writeWithDiagnostics($tree, new Options(extensions: [$claims]));
            $this->assertSame("a\n\n\n\n" . $text, $written->source);
            $this->assertCount(1, $written->diagnostics);
        }
    }

    public function testReadsTheSourceBesideAMatcherThatLooksAtTheColumn(): void
    {
        $claims = new ExtensionDefinition(
            'other.claim',
            '1',
            [],
            matcher: new Matcher(BlockExtensionForm::Fence, 'foo'),
            transform: static function (Claim $claim): ?BlockExtension {
                $fence = $claim->typedNode();

                return $fence instanceof CodeBlock && $fence->pos?->startColumn === 1
                    ? new BlockExtension([], 'other.claim', [$fence], '1')
                    : null;
            },
        );
        $div = self::extension('{"form":"div","name":"bar","body":"```foo\nq\n```\n"}');
        $list = '{"type":"list","marker":{"kind":"bullet","char":"-"},"spacing":"tight","children":['
            . '{"type":"list_item","children":[' . self::text('a') . ','
            . '{"type":"paragraph","children":[{"type":"small_caps","children":[]}]}]},'
            . '{"type":"list_item","children":[' . $div . ']}]}';
        $written = Carve::writeWithDiagnostics(self::tree($list), new Options(extensions: [$claims]));
        $this->assertSame("- a\n\n\n- ::: bar\n  ```foo\n  q\n  ```\n  :::\n", $written->source);
        $this->assertCount(2, $written->diagnostics);
    }

    /**
     * The first source of the second item is followed by a source whose reading depends on what stands around it.
     *
     * @return iterable<string, array{string, string, bool}>
     */
    public static function placedSources(): iterable
    {
        $hard = static fn (string $list): string => '{"type":"div","attrs":{"classes":["hardbreaks"]},"children":[' . $list . ']}';
        $lines = self::list(self::extension('{"form":"div","name":"foo","body":"a\nb\n"}'));
        $fences = self::list(self::extension('{"form":"div","name":"bar","body":"```foo\nq\n```\n\n```foo\nr\n```\n"}'));

        yield 'hard breaks of a div around it' => [
            $hard($lines),
            "  :::: \\\n  - ::: foo\n    a\n    b\n    :::\n  ::::\n",
            false,
        ];

        yield 'one of two fences is claimed' => [
            $fences,
            "  - ::: bar\n    ```foo\n    q\n    ```\n\n    ```foo\n    r\n    ```\n    :::\n",
            true,
        ];

        yield 'both' => [
            $hard($fences),
            "  :::: \\\n  - ::: bar\n    ```foo\n    q\n    ```\n\n    ```foo\n    r\n    ```\n    :::\n  ::::\n",
            true,
        ];
    }

    #[DataProvider('placedSources')]
    public function testReadsASourceAsItStandsInItsPlace(string $block, string $text, bool $claims): void
    {
        $extensions = $claims ? [
            self::fences(
                'other.claim',
                static fn (CodeBlock $fence): bool => $fence->value === "q\n" || $fence->pos?->startColumn === 1,
            ),
        ] : [];
        $empty = '{"type":"paragraph","children":[{"type":"small_caps","children":[]}]}';
        $list = '{"type":"list","marker":{"kind":"bullet","char":"-"},"spacing":"tight","children":['
            . '{"type":"list_item","children":[' . self::text('a') . ',' . $empty . ']},'
            . '{"type":"list_item","children":[' . self::extension('{"form":"div","name":"ok","body":"z\n"}') . ',' . $block . ']}]}';
        $written = Carve::writeWithDiagnostics(self::tree($list), new Options(extensions: $extensions));
        $this->assertSame("- a\n\n\n- ::: ok\n  z\n  :::\n\n" . $text, $written->source);
        $this->assertCount(2, $written->diagnostics);
    }

    /**
     * C2-X-049: with its own matcher the extension has to read back as itself, and a plain fence is a loss.
     */
    public function testReportsASourceThatItsOwnMatcherLeaves(): void
    {
        $own = self::fences('x.y', static fn (CodeBlock $fence): bool => $fence->pos?->startColumn === 1);
        $list = self::list(self::extension('{"form":"fence","name":"foo","body":"r\n"}'));
        $written = Carve::writeWithDiagnostics(self::tree($list), new Options(extensions: [$own]));
        $this->assertContains('structure-unspellable /children/0/children/0/children/0', array_map(
            static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path,
            $written->diagnostics,
        ));
    }

    /**
     * The recorded body, the body that is read, whether they stand in a hard-break div, and whether the read block is the
     * core block of the recorded one.
     *
     * @return iterable<string, array{string, string, bool, bool}>
     */
    public static function readBodies(): iterable
    {
        $foo = static fn (string $above, string $below = ''): string => "{$above}```foo\nq\n```\n{$below}\n```foo\nr\n```\n";

        yield 'same blocks' => [$foo("{#a .k}\n", "^ c\n"), $foo("{#a .k}\n", "^ c\n"), false, true];
        yield 'other id' => [$foo("{#a}\n"), $foo("{#b}\n"), false, false];
        yield 'other caption' => [$foo('', "^ c\n"), $foo('', "^ d\n"), false, false];
        yield 'same inline' => ["a :foo[b]{.k}\n", "a :foo[b]{.k}\n", false, true];
        yield 'other inline body' => ["a :foo[b]\n", "a :foo[c]\n", false, false];
        yield 'other inline name' => ["a :xyz[b]\n", "a :foo[b]\n", false, false];
        yield 'other inline class' => ["a :foo[b]{.k}\n", "a :foo[b]{.l}\n", false, false];
        yield 'claimed inline in another one' => ["a :xyz[:foo[b]]\n", "a :xyz[:foo[b]]\n", false, true];
        yield 'other inline in another one' => ["a :xyz[:foo[b]]\n", "a :xyz[:foo[c]]\n", false, false];
        yield 'inline extension in a caption' => [$foo('', "^ :xyz[t]\n"), $foo('', "^ :xyz[t]\n"), false, true];
        yield 'other inline extension in a caption' => [$foo('', "^ :xyz[t]\n"), $foo('', "^ :xyz[u]\n"), false, false];
        yield 'comment and hard break in an inline' => [
            "{.hardbreaks}\n:::: box\na :foo[aa %% end\nb]\n::::\n",
            "{.hardbreaks}\n:::: box\na :foo[aa %% end\nb]\n::::\n",
            false,
            true,
        ];

        $code = static fn (string $end): string => "{.hardbreaks}\n:::: box\na :foo[`x{$end}\ny`]\n::::\n";

        yield 'backslash in the code of an inline' => [$code('\\'), $code('\\'), false, true];
        yield 'new backslash in the code of an inline' => [$code(''), $code('\\'), false, false];
        yield 'hardbreaks class of a paragraph' => ["{.hardbreaks}\na :foo[a\nb]\n", "{.hardbreaks}\na :foo[a\nb]\n", false, true];
        yield 'hard break in a plain div' => ["a\nb\n", "a\\\nb\n", false, false];
        yield 'hard break in a hard-break div' => ["a\nb\n", "a\\\nb\n", true, true];
    }

    /**
     * The matchers stand behind the first line, so that the body on its own is claimed otherwise than below other text.
     */
    #[DataProvider('readBodies')]
    public function testComparesWhatAMatcherClaimed(string $body, string $read, bool $hard, bool $same): void
    {
        $w = new WriterState(new TreeSpell());
        $w->options = [

            'extensions' => [
                self::fences('other.claim', static fn (CodeBlock $fence): bool => $fence->value === "q\n" && $fence->pos?->startLine > 9),
                new ExtensionDefinition(
                    'other.inline',
                    '1',
                    [],
                    matcher: new Matcher(InlineExtensionForm::Inline, 'foo'),
                    transform: static function (Claim $claim): ?InlineExtension {
                        $inline = $claim->typedNode();

                        return $inline instanceof InlineExtension && $inline->pos?->startLine > 9
                        ? new InlineExtension($inline->children, 'other.inline', '1', fallback: [])
                        : null;
                    },
                ),
            ],
        ];
        $extension = new BlockExtension([], 'x.y', [], '1', source: new BlockExtensionSource(BlockExtensionForm::Div, 'bar', $body));
        $blocks = Compare::parseChunk($w, str_repeat("%% c\n", 9) . "\n::: bar\n{$read}:::\n")->children();
        $this->assertSame($same, (new BlockSources($w, $hard))->readBack(Node::view($extension, null), $blocks[count($blocks) - 1]));
    }

    /**
     * @param string $name
     * @param \Closure(\MarkupCarve\Carve\Ast\Node\CodeBlock): bool $takes
     */
    private static function fences(string $name, Closure $takes): ExtensionDefinition
    {
        return new ExtensionDefinition(
            $name,
            '1',
            [],
            matcher: new Matcher(BlockExtensionForm::Fence, 'foo'),
            transform: static function (Claim $claim) use ($name, $takes): ?BlockExtension {
                $fence = $claim->typedNode();

                return $fence instanceof CodeBlock && $takes($fence) ? new BlockExtension([], $name, [$fence], '1') : null;
            },
        );
    }

    private static function list(string $block): string
    {
        return '{"type":"list","marker":{"kind":"bullet","char":"-"},"spacing":"tight","children":['
            . '{"type":"list_item","children":[' . $block . ']}]}';
    }

    private static function text(string $value): string
    {
        return '{"type":"paragraph","children":[{"type":"text","value":"' . $value . '"}]}';
    }

    private static function extension(string $source, string $fields = '', string $fallback = ''): string
    {
        return '{"type":"block_extension","name":"x.y","version":"1","children":[],"fallback":[' . $fallback . '],"source":'
            . $source . $fields . '}';
    }

    /**
     * @param string $source
     * @param list<string> $losses
     * @param string ...$blocks
     */
    private function assertWritten(string $source, array $losses, string ...$blocks): void
    {
        $written = Carve::writeWithDiagnostics(self::tree(...$blocks));
        $this->assertSame($source, $written->source);
        $this->assertSame($losses, array_map(
            static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path,
            $written->diagnostics,
        ));
    }

    private static function tree(string ...$blocks): Document
    {
        $json = '{"type":"document","astVersion":"3.0","extensions":[{"name":"x.y","version":"1","required":false,"slots":[]}],'
            . '"children":[' . implode(',', $blocks) . ']}';

        return Carve::decodeTree(str_replace(["\n", "\t"], ['\n', '\t'], $json));
    }
}
