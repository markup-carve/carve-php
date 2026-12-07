<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Snippet\Expander as SnippetExpander;
use stdClass;

/**
 * Encodes a tree to the JSON of ast-schema.json. Positions are derived here from the byte
 * offsets the parser kept (C2-A-140, C2-A-141): lines and columns from 1, columns in code points.
 *
 * @internal
 */
final class TreeEncoder
{
    use TreeEncodingWalk;

    /**
     * @var int Bytes between two column checkpoints of a line.
     */
    private const CHECKPOINT = 1024;

    /**
     * @var array{type: string, header: false, children: array{array{type: string, children: array{}}}, __lintEmptyCell: true}
     */
    private const EMPTY_TABLE_CELL_FOR_LINT = [
        'type' => 'table_cell',
        'header' => false,
        'children' => [['type' => 'cell_paragraph', 'children' => []]],
        '__lintEmptyCell' => true,
    ];

    /**
     * @var array{type: string, header: false, children: array{array{type: string, children: array{}}}}
     */
    private const EMPTY_TABLE_CELL_FOR_WRITER = [
        'type' => 'table_cell',
        'header' => false,
        'children' => [['type' => 'cell_paragraph', 'children' => []]],
    ];

    /**
     * @var array{
     *     type: \MarkupCarve\Carve\Ast\NodeType,
     *     header: false,
     *     children: array{array{type: \MarkupCarve\Carve\Ast\NodeType, children: array{}}}
     * }
     */
    private const EMPTY_TABLE_CELL_WITH_KINDS = [
        'type' => NodeType::TableCell,
        'header' => false,
        'children' => [['type' => NodeType::CellParagraph, 'children' => []]],
    ];

    /**
     * The writer's node kinds by name; a table lookup costs less than `NodeType::from()` for every node.
     *
     * @var array<string, \MarkupCarve\Carve\Ast\NodeType>
     */
    private const KINDS = [
        'abbreviation' => NodeType::Abbreviation,
        'abbreviation_def' => NodeType::AbbreviationDef,
        'admonition' => NodeType::Admonition,
        'autolink' => NodeType::Autolink,
        'block_extension' => NodeType::BlockExtension,
        'block_quote' => NodeType::BlockQuote,
        'caption' => NodeType::Caption,
        'caption_number' => NodeType::CaptionNumber,
        'cell_paragraph' => NodeType::CellParagraph,
        'citation' => NodeType::Citation,
        'citation_definition' => NodeType::CitationDefinition,
        'citation_group' => NodeType::CitationGroup,
        'code' => NodeType::Code,
        'code_block' => NodeType::CodeBlock,
        'comment' => NodeType::Comment,
        'critic_comment' => NodeType::CriticComment,
        'definition_description' => NodeType::DefinitionDescription,
        'definition_list' => NodeType::DefinitionList,
        'definition_term' => NodeType::DefinitionTerm,
        'delete' => NodeType::Delete,
        'directive' => NodeType::Directive,
        'div' => NodeType::Div,
        'document' => NodeType::Document,
        'emphasis' => NodeType::Emphasis,
        'figure_group' => NodeType::FigureGroup,
        'footnote' => NodeType::Footnote,
        'footnote_ref' => NodeType::FootnoteRef,
        'frontmatter' => NodeType::Frontmatter,
        'hard_break' => NodeType::HardBreak,
        'heading' => NodeType::Heading,
        'highlight' => NodeType::Highlight,
        'image' => NodeType::Image,
        'include' => NodeType::IncludeNode,
        'inline_extension' => NodeType::InlineExtension,
        'inline_footnote' => NodeType::InlineFootnote,
        'insert' => NodeType::Insert,
        'leaf_extension' => NodeType::LeafExtension,
        'line' => NodeType::Line,
        'line_block' => NodeType::LineBlock,
        'link' => NodeType::Link,
        'link_reference_definition' => NodeType::LinkReferenceDefinition,
        'list' => NodeType::ListNode,
        'list_item' => NodeType::ListItem,
        'literal_inline' => NodeType::LiteralInline,
        'math' => NodeType::Math,
        'mention' => NodeType::Mention,
        'non_breaking_space' => NodeType::NonBreakingSpace,
        'paragraph' => NodeType::Paragraph,
        'raw_block' => NodeType::RawBlock,
        'raw_inline' => NodeType::RawInline,
        'ruby' => NodeType::Ruby,
        'section' => NodeType::Section,
        'small_caps' => NodeType::SmallCaps,
        'smart_punctuation' => NodeType::SmartPunctuation,
        'snippet_definition' => NodeType::SnippetDefinition,
        'snippet_use' => NodeType::SnippetUse,
        'soft_break' => NodeType::SoftBreak,
        'span' => NodeType::Span,
        'strike' => NodeType::Strike,
        'strong' => NodeType::Strong,
        'subscript' => NodeType::Subscript,
        'superscript' => NodeType::Superscript,
        'symbol' => NodeType::Symbol,
        'table' => NodeType::Table,
        'table_body' => NodeType::TableBody,
        'table_cell' => NodeType::TableCell,
        'table_column' => NodeType::TableColumn,
        'table_foot' => NodeType::TableFoot,
        'table_head' => NodeType::TableHead,
        'table_row' => NodeType::TableRow,
        'tag' => NodeType::Tag,
        'text' => NodeType::Text,
        'thematic_break' => NodeType::ThematicBreak,
        'underline' => NodeType::Underline,
        'xref' => NodeType::Xref,
        'ruby_pair' => NodeType::RubyPair,
    ];

    /**
     * C2-A-058: these optional extension fields have no empty encoding.
     *
     * @var array<string, true>
     */
    public const OMIT_EMPTY = ['props' => true, 'slots' => true, 'payload' => true, 'resourceIds' => true];

    /**
     * The string fields `node()` does not copy as they are: an omitted expansion and the title it encodes first.
     *
     * @var array<string, true>
     */
    private const WALKED_STRINGS = ['expansion' => true, 'title' => true];

    /**
     * @var array<int>
     */
    private array $lineStarts = [];

    private string $s = '';

    private int $bom = 0;

    private int $cacheLine = -1;

    private int $cacheOffset = 0;

    private int $cacheCol = 0;

    /**
     * @var array<int, list<array{0: int, 1: int}>> By line: byte offset and column at about every 1 KB, at code point starts.
     */
    private array $checkpoints = [];

    /**
     * @var array<string, string>
     */
    private array $sources = [];

    private ?string $currentFile = null;

    private bool $release = false;

    private bool $compactEmptyCells = false;

    private bool $renderView = false;

    private ?Node $root = null;

    /**
     * Whether a `pos` that TreeDecoder packed is left out, and how many bytes the JSON would have held for those.
     */
    private bool $omitPackedPos = false;

    private int $omittedPosBytes = 0;

    /**
     * Positions as the list `[startOffset, endOffset]` only.
     */
    private bool $offsetsOnly = false;

    /**
     * Node kinds as `NodeType` cases, the form the writer reads.
     */
    private bool $kinds = false;

    /**
     * Positions of the main source as the int `startOffset << 32 | endOffset` (lint).
     */
    private bool $packedPos = false;

    /**
     * @var int Entries `$keyJson` holds before it is emptied; object keys a document writes itself can be many.
     */
    private const KEY_JSON_LIMIT = 4096;

    /**
     * @var array<string|int, string> The JSON of each object key written so far.
     */
    private static array $keyJson = [];

    /**
     * @var array<int, array<bool>>
     */
    private array $omittedAbbreviationExpansions = [];

    /**
     * @var array<int, int>
     */
    private array $abbreviationExpansionIndexes = [];

    /**
     * @var array{0: int, 1: int, 2: array<string, int>}|null The last position, which a wrapper of one child repeats.
     */
    private ?array $lastPos = null;

    /**
     * @param \MarkupCarve\Carve\Node $root
     * @param string|null $source Null for a tree without positions.
     *
     * @return string
     */
    public static function json(Node $root, ?string $source): string
    {
        $encoder = new self();
        $out = '';
        self::canonicalJson($encoder->encode($root, $source), $out);

        return $out;
    }

    public static function renderViewJson(Node $root, ?string $source): string
    {
        $encoder = new self();
        $encoder->renderView = true;
        $out = '';
        self::canonicalJson($encoder->encode($root, $source), $out);

        return $out;
    }

    /**
     * The render-view shape of a subtree as the encoder's array form, positions from `$sources` (`''` is the main source).
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param array<string, string> $sources
     *
     * @return array<string, mixed>
     */
    public static function subtreeView(Node $node, array $sources): array
    {
        $encoder = new self();
        $encoder->renderView = true;

        return $encoder->encode($node, $sources[''] ?? null, $sources);
    }

    public static function materializeRenderOrigins(Node $root, ?string $source): void
    {
        $encoder = new self();
        $encoder->sources = $root->includeSources;
        if ($source !== null) {
            $encoder->sources[''] = $source;
            $encoder->setSource('');
        }
        $pending = [$root];
        while ($pending !== []) {
            $node = array_pop($pending);
            if (is_array($node->layout['renderOrigin'] ?? null) && is_string($node->layout['renderOrigin']['name'] ?? null)) {
                $node->f['origin'] = $encoder->renderOrigin($node->layout['renderOrigin']);
                unset($node->layout['renderOrigin']);
            }
            SnippetExpander::eachList($node, static function (array &$nodes) use (&$pending): void {
                foreach ($nodes as $child) {
                    if ($child instanceof Node) {
                        $pending[] = $child;
                    }
                }
            });
        }
    }

    /**
     * `json()` of a tree without positions from a source, leaving out every `pos` TreeDecoder packed.
     *
     * @return array{0: string, 1: int} The JSON and the length the JSON of `json()` has.
     */
    public static function jsonWithoutPackedPositions(Node $root): array
    {
        $encoder = new self();
        $encoder->omitPackedPos = true;
        $out = '';
        self::canonicalJson($encoder->encode($root, null), $out);

        return [$out, strlen($out) + $encoder->omittedPosBytes];
    }

    /**
     * The decoded AST shape for consumers that do not need canonical JSON or positions.
     *
     * @return array<string, mixed>
     */
    public static function decoded(Node $root, bool $kinds = false): array
    {
        $encoder = new self();
        $encoder->kinds = $kinds;
        $tree = $encoder->encode($root, null);
        self::decodedArray($tree);

        return $tree;
    }

    /**
     * The writer needs a cell's place in its row, but an empty cell carries no
     * content or fields that differ from any other empty cell.
     *
     * @param \MarkupCarve\Carve\Node $root
     * @param bool $kinds Node kinds as `NodeType` cases, the tree the writer reads.
     *
     * @return array<string, mixed>
     */
    public static function decodedForWriter(Node $root, bool $kinds = false): array
    {
        $encoder = new self();
        $encoder->release = true;
        $encoder->compactEmptyCells = true;
        $encoder->kinds = $kinds;
        $tree = $encoder->encode($root, null);
        self::decodedArray($tree);

        return $tree;
    }

    /**
     * The decoded AST shape with the positions of `$source`, without canonical JSON.
     * The children of `$root` are released while it is encoded.
     *
     * @param \MarkupCarve\Carve\Node $root
     * @param string $source
     * @param bool $kinds Node kinds as `NodeType` cases, the form the writer reads.
     *
     * @return array<string, mixed>
     */
    public static function decodedWithPositions(Node $root, string $source, bool $kinds = false): array
    {
        $encoder = new self();
        $encoder->kinds = $kinds;
        $tree = $encoder->encodeReleasing($root, $source);
        self::decodedArray($tree);

        return $tree;
    }

    /**
     * The decoded AST shape whose `pos` is `startOffset << 32 | endOffset` (`offsets()` reads it back), for the writer's
     * read-back of its own candidate: one integer per node and not an array keeps a 128 KB read-back a third smaller.
     * The children of `$root` are released while it is encoded.
     *
     * @param \MarkupCarve\Carve\Node $root
     * @param string $source
     * @param bool $kinds Node kinds as `NodeType` cases, the form the writer compares.
     *
     * @return array<string, mixed>
     */
    public static function decodedWithOffsets(Node $root, string $source, bool $kinds = false): array
    {
        $encoder = new self();
        $encoder->offsetsOnly = true;
        $encoder->kinds = $kinds;
        $tree = $encoder->encodeReleasing($root, $source);
        self::decodedArray($tree);

        return $tree;
    }

    /**
     * The start and end offset of a `pos` of `decodedWithOffsets()`; a `[start, end]` array is read as it is.
     *
     * @param mixed $pos
     *
     * @return array{int, int}|null
     */
    public static function offsets(mixed $pos): ?array
    {
        if (is_int($pos)) {
            return [$pos >> 32, $pos & 0xFFFFFFFF];
        }
        if (is_array($pos) && is_int($pos[0] ?? null) && is_int($pos[1] ?? null)) {
            return [$pos[0], $pos[1]];
        }

        return null;
    }

    /**
     * @param array<mixed> $value
     *
     * @return void
     */
    private static function decodedArray(array &$value): void
    {
        $changed = false;
        $value = self::withArrays($value, $changed);
    }

    /**
     * `$value` with every object as an array. It is written only where an object stands below it, so a tree without one
     * is walked but not copied.
     *
     * @param array<mixed> $value
     * @param bool $changed Set where an object was found.
     *
     * @return array<mixed>
     */
    private static function withArrays(array $value, bool &$changed): array
    {
        foreach ($value as $key => $item) {
            $below = false;
            if ($item instanceof stdClass) {
                $value[$key] = self::withArrays(get_object_vars($item), $below);
                $changed = true;
            } elseif (is_array($item)) {
                $item = self::withArrays($item, $below);
                if ($below) {
                    $value[$key] = $item;
                    $changed = true;
                }
            }
        }

        return $value;
    }

    /**
     * C2-A-217: a decoded tree value as JCS bytes.
     *
     * @param mixed $value
     *
     * @return string
     */
    public static function canonical(mixed $value): string
    {
        $out = '';
        self::canonicalJson($value, $out);

        return $out;
    }

    /**
     * C2-A-217: JCS orders object keys by UTF-16 code units and keeps array order. Written in one pass,
     * so no sorted copy of the tree is held beside it.
     */
    private static function canonicalJson(mixed $value, string &$out): void
    {
        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
        } elseif (!is_array($value)) {
            $out .= self::jsonScalar($value);

            return;
        } elseif (array_is_list($value)) {
            $out .= '[';
            $first = true;
            foreach ($value as $item) {
                if (!$first) {
                    $out .= ',';
                }
                $first = false;
                self::canonicalJson($item, $out);
            }
            $out .= ']';

            return;
        }
        self::sortKeys($value);
        $out .= '{';
        $first = true;
        foreach ($value as $key => $item) {
            if (!$first) {
                $out .= ',';
            }
            $first = false;
            $out .= self::$keyJson[$key] ??= self::jsonScalar((string)$key);
            $out .= ':';
            self::canonicalJson($item, $out);
        }
        $out .= '}';
        if (count(self::$keyJson) > self::KEY_JSON_LIMIT) {
            self::$keyJson = [];
        }
    }

    /**
     * Orders keys by UTF-16 code units. On ASCII keys that is byte order; otherwise each key is converted once, not
     * once per comparison.
     *
     * @param array<mixed> $value
     */
    public static function sortKeys(array &$value): void
    {
        $keys = array_keys($value);
        if (preg_match('/[\x80-\xFF]/', implode('', $keys)) !== 1) {
            ksort($value, SORT_STRING);

            return;
        }
        $units = [];
        foreach ($keys as $key) {
            $units[$key] = mb_convert_encoding((string)$key, 'UTF-16BE', 'UTF-8');
        }
        asort($units, SORT_STRING);
        $sorted = [];
        foreach ($units as $key => $_) {
            $sorted[$key] = $value[$key];
        }
        $value = $sorted;
    }

    /**
     * The JSON string and number spellings of RFC 8785.
     */
    private static function jsonScalar(mixed $value): string
    {
        if (is_float($value)) {
            return self::jsonNumber($value);
        }

        $json = json_encode(
            $value,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS | JSON_INVALID_UTF8_SUBSTITUTE,
        );

        return $json === false ? 'null' : $json;
    }

    private static function jsonNumber(float $value): string
    {
        if ($value === 0.0) {
            return '0';
        }
        $text = (string)json_encode($value);
        if (!str_contains($text, 'e')) {
            return $text;
        }
        [$mantissa, $power] = explode('e', $text, 2);
        $exponent = (int)$power;
        if ($value < 0) {
            $sign = '-';
            $mantissa = substr($mantissa, 1);
        } else {
            $sign = '';
        }
        $mantissa = rtrim(rtrim($mantissa, '0'), '.');
        if (abs($value) < 1e-6 || abs($value) >= 1e21) {
            return $sign . $mantissa . 'e' . ($exponent >= 0 ? '+' : '') . $exponent;
        }
        $point = strpos($mantissa, '.');
        $before = $point === false ? strlen($mantissa) : $point;
        $digits = str_replace('.', '', $mantissa);
        $place = $before + $exponent;
        if ($place <= 0) {
            return $sign . '0.' . str_repeat('0', -$place) . $digits;
        }

        return $sign . ($place >= strlen($digits)
            ? $digits . str_repeat('0', $place - strlen($digits))
            : substr($digits, 0, $place) . '.' . substr($digits, $place));
    }

    /**
     * @param \MarkupCarve\Carve\Node $root
     * @param string|null $source
     * @param array<string, string> $includeSources The included files of a subtree, whose root holds none.
     *
     * @return array<string, mixed>
     */
    public function encode(Node $root, ?string $source, array $includeSources = []): array
    {
        $this->root = $root;
        $length = $source !== null ? strlen($source) : ($root->f['srcByteLength'] ?? 0);
        $length = is_int($length) && $length > 0 ? $length : 0;
        [, $this->omittedAbbreviationExpansions] = self::expansionDecisions($root, $length);
        $this->abbreviationExpansionIndexes = [];
        $this->sources = $root->includeSources + $includeSources;
        if ($source !== null) {
            $this->sources[''] = $source;
            $this->setSource('');
        }

        return $this->node($root, $source !== null);
    }

    public static function limitParsedExpansions(Node $root, int $sourceLength): void
    {
        [$nodes, $omitted] = self::expansionDecisions($root, $sourceLength);
        foreach ($omitted as $id => $decisions) {
            if (in_array(true, $decisions, true)) {
                unset($nodes[$id]->f['expansion']);
            }
        }
    }

    /**
     * @return array{array<int, \MarkupCarve\Carve\Node>, array<int, array<bool>>}
     */
    private static function expansionDecisions(Node $root, int $sourceLength): array
    {
        $remaining = max(1000000, min($sourceLength, intdiv(PHP_INT_MAX, 8)) * 8);
        $omitted = [];
        $nodes = [];
        $stack = [$root];
        while ($stack !== []) {
            $node = array_pop($stack);
            $id = spl_object_id($node);
            if ($node->type === 'abbreviation' && is_string($node->f['expansion'] ?? null)) {
                $nodes[$id] = $node;
                $cost = strlen($node->f['expansion']);
                if ($cost > $remaining) {
                    $omitted[$id][] = true;
                } else {
                    $remaining -= $cost;
                    $omitted[$id][] = false;
                }
            }
            $children = [];
            if (isset($node->f['title'])) {
                self::appendNodes($node->f['title'], $children);
            }
            foreach ($node->children ?? [] as $child) {
                $children[] = $child;
            }
            foreach ($node->f as $key => $value) {
                // A scalar field holds no node; most fields are scalars.
                if ($key !== 'title' && (is_array($value) || $value instanceof Node)) {
                    self::appendNodes($value, $children);
                }
            }
            for ($i = count($children) - 1; $i >= 0; $i--) {
                $stack[] = $children[$i];
            }
        }

        return [$nodes, $omitted];
    }

    /**
     * @param mixed $value
     * @param array<\MarkupCarve\Carve\Node> $out
     */
    private static function appendNodes(mixed $value, array &$out): void
    {
        if ($value instanceof Node) {
            $out[] = $value;

            return;
        }
        if (is_array($value)) {
            foreach ($value as $child) {
                self::appendNodes($child, $out);
            }
        }
    }

    /**
     * `encode()` for a caller that drops the tree afterward: each child list is emptied as it is encoded, so the parsed
     * tree and its encoding are not both held whole.
     *
     * @param \MarkupCarve\Carve\Node $root
     * @param string $source
     *
     * @return array<string, mixed>
     */
    public function encodeReleasing(Node $root, string $source): array
    {
        $this->release = true;
        try {
            return $this->encode($root, $source);
        } finally {
            $this->release = false;
        }
    }

    /**
     * Lint only reads an empty, unadorned cell to count its row's columns. Its
     * four cell rules cannot report on that cell, so share one value for every
     * such cell and omit it from lint's node walk.
     *
     * @return array<string, mixed>
     */
    public function encodeForLint(Node $root, string $source, bool $release = true): array
    {
        $this->compactEmptyCells = true;
        $this->packedPos = true;

        return $release ? $this->encodeReleasing($root, $source) : $this->encode($root, $source);
    }

    /**
     * An encoder that only expands the packed positions of `$source`, see `position()`.
     */
    public static function positions(string $source): self
    {
        $encoder = new self();
        $encoder->sources[''] = $source;
        $encoder->setSource('');

        return $encoder;
    }

    /**
     * The `pos` the encoder writes for a packed position of the source given to `positions()`.
     *
     * @return array<string, int>
     */
    public function position(int $packed): array
    {
        return $this->pos($packed >> 32, $packed & 0xFFFFFFFF);
    }

    /**
     * Build the readonly position while a typed subtree closes, using the same source index as AST encoding.
     */
    public function typedPosition(int $start, int $end, ?string $file = null): Position
    {
        [$startLine, $startColumn] = $this->lineColumn($start);
        [$endLine, $endColumn] = $this->lineColumn($end);

        return new Position($startLine, $endLine, $startColumn, $endColumn, $start, $end, $file);
    }
}
