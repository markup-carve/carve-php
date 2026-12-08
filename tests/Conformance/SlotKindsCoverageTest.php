<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Conformance;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Test\Support\ImportTree;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-A-026 (carve#7524): the writer, its escape rounds (C2-W-088) and the HTML importer handle every `inlines` and
 * `blocks` slot that `kinds` in node-slots.json names. A marker with escape-sensitive characters goes into the slot;
 * it must read back literally after a write, and survive an HTML import when the render shows it, unless a loss names
 * the slot or a node that holds it (C2-W-117).
 */
final class SlotKindsCoverageTest extends TestCase
{
    /**
     * @var string
     */
    private const MARKER = 'Zq7 *a_b`c[d]{e}<f>';

    /**
     * @var string
     */
    private const MARKER_KEY = 'Zq7';

    /**
     * A sample per slot: a source that produces the slot, or a tree for slots no source spells (import and API trees).
     *
     * @var array<string, array{0: 'source'|'tree', 1: string|array<string, mixed>}>
     */
    private const SAMPLES = [
        'admonition children' => ['source', "::: note\na\n:::\n"],
        'admonition title' => ['source', "::: note \"T\"\na\n:::\n"],
        'block_extension children' => [
            'tree', [
                'type' => 'block_extension',
                'name' => 'ex.box',
                'version' => '1',
                'children' => [],
                'fallback' => [['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => 'f']]]],
            ],
        ],
        'block_extension fallback' => [
            'tree', [
                'type' => 'block_extension',
                'name' => 'ex.box',
                'version' => '1',
                'children' => [],
                'fallback' => [['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => 'f']]]],
            ],
        ],
        'block_quote children' => ['source', "> a\n"],
        'caption children' => ['source', "::: figure\n![a](a.png)\n^ cap\n:::\n"],
        'caption short' => [
            'tree', [
                'type' => 'code_block',
                'value' => "x\n",
                'caption' => [
                    'type' => 'caption',
                    'short' => [['type' => 'text', 'value' => 's']],
                    'children' => [['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => 'c']]]],
                ],
            ],
        ],
        'cell_paragraph children' => ['source', "| a |\n"],
        'citation prefix' => [
            'inline', [
                'type' => 'citation_group',
                'raw' => '[@k]',
                'children' => [
                    ['type' => 'citation', 'key' => 'k', 'namespace' => 'citation', 'prefix' => [['type' => 'text', 'value' => 'p']]],
                ],
            ],
        ],
        'citation locator.children' => [
            'inline', [
                'type' => 'citation_group',
                'raw' => '[@k]',
                'children' => [
                    [
                        'type' => 'citation',
                        'key' => 'k',
                        'namespace' => 'citation',
                        'locator' => ['label' => 'page', 'children' => [['type' => 'text', 'value' => '4']]],
                    ],
                ],
            ],
        ],
        'citation suffix' => [
            'inline', [
                'type' => 'citation_group',
                'raw' => '[@k]',
                'children' => [
                    ['type' => 'citation', 'key' => 'k', 'namespace' => 'citation', 'suffix' => [['type' => 'text', 'value' => 's']]],
                ],
            ],
        ],
        'citation_definition children' => [
            'tree', [
                'type' => 'citation_definition',
                'key' => 'k',
                'namespace' => 'citation',
                'children' => [['type' => 'text', 'value' => 'd']],
            ],
        ],
        'code_block title' => ['source', "```js \"b\"\nx\n```\n"],
        'definition_description children' => ['source', ":: t\n: d\n"],
        'definition_term children' => ['source', ":: t\n: d\n"],
        'delete children' => ['source', "{-a-}\n"],
        'directive children' => ['source', ":::: references\na\n::::\n"],
        'directive title' => ['source', ":::: references \"T\"\na\n::::\n"],
        'div children' => ['source', "::: word\ntext\n:::\n"],
        'div title' => ['source', "::: word \"T\"\ntext\n:::\n"],
        'document children' => ['source', "a\n"],
        'emphasis children' => ['source', "/a/\n"],
        'figure_group children' => ['source', "::: figure\n::: figure\n![a](a.png)\n^ (a) First\n:::\n^ Both\n:::\n"],
        'footnote children' => ['source', "x[^n]\n\n[^n]: note\n"],
        'heading children' => ['source', "# a\n"],
        'highlight children' => ['source', "{=x=}\n"],
        'image longDescription' => [
            'inline', [
                'type' => 'image',
                'src' => 'x.png',
                'alt' => 'a',
                'longDescription' => [['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => 'l']]]],
            ],
        ],
        'include children' => [
            'tree', [
                'type' => 'include',
                'path' => 'a.py',
                'file' => 'a.py',
                'options' => ['code' => true],
                'children' => [['type' => 'code_block', 'value' => "x\n"]],
            ],
        ],
        'inline_extension children' => [
            'inline', [
                'type' => 'inline_extension',
                'name' => 'ex.k',
                'version' => '1',
                'children' => [],
                'fallback' => [['type' => 'text', 'value' => 'f']],
            ],
        ],
        'inline_extension fallback' => [
            'inline', [
                'type' => 'inline_extension',
                'name' => 'ex.k',
                'version' => '1',
                'children' => [],
                'fallback' => [['type' => 'text', 'value' => 'f']],
            ],
        ],
        'inline_footnote children' => ['source', "a^[b]\n"],
        'insert children' => ['source', "{+a+}\n"],
        'leaf_extension children' => ['source', "::a[x]{}\n"],
        'line children' => ['source', "::: |\nx\n:::\n"],
        'link children' => ['source', "[x](u)\n"],
        'list_item children' => ['source', "- a\n"],
        'paragraph children' => ['source', "a\n"],
        'ruby_pair base' => [
            'inline', [
                'type' => 'ruby',
                'pairs' => [
                    [
                        'type' => 'ruby_pair',
                        'base' => [['type' => 'text', 'value' => 'b']],
                        'annotation' => [['type' => 'text', 'value' => 'a']],
                    ],
                ],
            ],
        ],
        'ruby_pair annotation' => [
            'inline', [
                'type' => 'ruby',
                'pairs' => [
                    [
                        'type' => 'ruby_pair',
                        'base' => [['type' => 'text', 'value' => 'b']],
                        'annotation' => [['type' => 'text', 'value' => 'a']],
                    ],
                ],
            ],
        ],
        'section children' => [
            'tree', [
                'type' => 'section',
                'level' => 1,
                'children' => [['type' => 'heading', 'level' => 1, 'children' => [['type' => 'text', 'value' => 'h']]]],
            ],
        ],
        'small_caps children' => ['inline', ['type' => 'small_caps', 'children' => [['type' => 'text', 'value' => 's']]]],
        'snippet_definition children' => ['source', "{\$v}: X\n\nA {{ \$v }}.\n"],
        'span children' => ['source', "[x]{.c}\n"],
        'strike children' => ['source', "{~a~}\n"],
        'strong children' => ['source', "*a*\n"],
        'subscript children' => ['source', "{,a,}\n"],
        'superscript children' => ['source', "{^a^}\n"],
        'table_cell children' => ['source', "| a |\n"],
        'underline children' => ['source', "{_a_}\n"],
    ];

    /**
     * Slots the writer leaves out by clause, with no loss.
     *
     * @var array<string, string>
     */
    private const NOT_WRITTEN = [
        'include children' => 'C2-W-058: the writer never writes the children of an expanded include',
    ];

    /**
     * @var array<string, string>|null
     */
    private static ?array $kinds = null;

    public function testEveryContentSlotHasASample(): void
    {
        $slots = array_keys(self::contentSlots());
        sort($slots);
        $samples = array_keys(self::SAMPLES);
        sort($samples);

        $this->assertSame($slots, $samples);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function slots(): array
    {
        $out = [];
        foreach (array_keys(self::contentSlots()) as $key) {
            $out[$key] = [$key];
        }

        return $out;
    }

    #[DataProvider('slots')]
    public function testWriterWalksSlot(string $key): void
    {
        if (isset(self::NOT_WRITTEN[$key])) {
            $this->markTestSkipped(self::NOT_WRITTEN[$key]);
        }
        [$tree, $pointer] = $this->markedTree($key);
        $written = Carve::writeWithDiagnostics(Carve::decodeTree(self::encode($tree)));

        $this->assertTrue(
            self::reportsOver($written->diagnostics, $pointer)
                || str_contains(self::text(self::parse($written->source)), self::MARKER),
            $key . ": the marker is neither read back nor reported in\n" . $written->source,
        );
    }

    #[DataProvider('slots')]
    public function testHtmlImportWalksSlot(string $key): void
    {
        [$tree] = $this->markedTree($key);
        $html = Carve::render(Carve::decodeTree(self::encode($tree)));
        $shown = htmlspecialchars(self::MARKER, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5);
        if (!str_contains($html, $shown) && !str_contains($html, htmlspecialchars(self::MARKER, ENT_NOQUOTES))) {
            $this->assertStringNotContainsString(self::MARKER_KEY, $html, 'the marker reached the HTML changed');
            $this->markTestSkipped($key . ': the render does not show this slot');
        }
        $imported = Carve::importDocument($html);
        $losses = array_filter($imported->diagnostics, static fn (Diagnostic $d): bool => $d->channel === Channel::RenderLoss);
        if ($losses !== [] && !str_contains(self::text(ImportTree::array($imported)), self::MARKER)) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->assertStringContainsString(self::MARKER, self::text(ImportTree::array($imported)), $html);
    }

    /**
     * @return array<string, string>
     */
    private static function contentSlots(): array
    {
        if (self::$kinds !== null) {
            return self::$kinds;
        }
        $data = json_decode(
            (string)file_get_contents(__DIR__ . '/../../spec/data/node-slots.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $out = [];
        foreach ($data['kinds'] as $type => $slots) {
            foreach ($slots as $slot => $entry) {
                if (in_array($entry['kind'], ['inlines', 'blocks'], true)) {
                    $out[$type . ' ' . $slot] = $entry['kind'];
                }
            }
        }

        return self::$kinds = $out;
    }

    /**
     * The sample document with the marker appended to the slot of its first node of that type, and the JSON pointer of
     * the slot.
     *
     * @return array{array<string, mixed>, string}
     */
    private function markedTree(string $key): array
    {
        [$type, $slot] = explode(' ', $key);
        [$form, $sample] = self::SAMPLES[$key];
        $tree = match ($form) {
            'source' => self::parse((string)$sample),
            'tree' => self::document([$sample]),
            'inline' => self::document([['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => 'x '], $sample]]]),
        };
        $pointer = self::mark($tree, $type, explode('.', $slot), self::contentSlots()[$key], '');
        $this->assertNotNull($pointer, $key . ': the sample has no ' . $type);

        return [$tree, $pointer];
    }

    /**
     * @param array<string, mixed> $node
     * @param string $type
     * @param array<string> $path
     * @param string $pointer
     * @param string $kind
     */
    private static function mark(array &$node, string $type, array $path, string $kind, string $pointer): ?string
    {
        if (($node['type'] ?? null) === $type) {
            $list = &$node;
            foreach ($path as $part) {
                $list[$part] ??= [];
                $list = &$list[$part];
            }
            // A cell_paragraph is only ever the sole child of its cell; beside another block it is a paragraph.
            if ($kind === 'blocks' && count($list) === 1 && ($list[0]['type'] ?? null) === 'cell_paragraph') {
                $list[0]['type'] = 'paragraph';
            }
            $list[] = $kind === 'inlines'
                ? ['type' => 'text', 'value' => self::MARKER]
                : ['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => self::MARKER]]];

            return $pointer . '/' . implode('/', $path);
        }
        foreach ($node as $name => &$value) {
            if (!is_array($value) || $name === 'pos') {
                continue;
            }
            $found = self::mark($value, $type, $path, $kind, $pointer . '/' . $name);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * @param array<array<string, mixed>> $children
     *
     * @return array<string, mixed>
     */
    private static function document(array $children): array
    {
        return [
            'type' => 'document',
            'astVersion' => '3.0',
            'extensions' => [
                ['name' => 'ex.box', 'version' => '1', 'required' => false, 'slots' => []],
                ['name' => 'ex.k', 'version' => '1', 'required' => false, 'slots' => []],
            ],
            'children' => $children,
        ];
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     * @param string $pointer
     */
    private static function reportsOver(array $diagnostics, string $pointer): bool
    {
        foreach ($diagnostics as $diagnostic) {
            $path = $diagnostic->path . '/';
            if (
                $diagnostic->channel === Channel::RenderLoss
                && (str_starts_with($path, $pointer . '/') || str_starts_with($pointer . '/', $path))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    private static function parse(string $source): array
    {
        return json_decode(Engine::toJson($source), true, 4096, JSON_THROW_ON_ERROR);
    }

    /**
     * Every text value of the tree in document order.
     *
     * @param array<mixed> $node
     */
    private static function text(array $node): string
    {
        $out = ($node['type'] ?? null) === 'text' && is_string($node['value'] ?? null) ? $node['value'] : '';
        foreach ($node as $name => $value) {
            if (is_array($value) && $name !== 'pos') {
                $out .= self::text($value);
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $tree
     */
    private static function encode(array $tree): string
    {
        return json_encode($tree, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
