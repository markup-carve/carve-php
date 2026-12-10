<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Resolve;

use Closure;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Html\Typed\TypedPlainText as WrittenPlainText;
use MarkupCarve\Carve\Inline\InlineBuilder;
use MarkupCarve\Carve\Node;
use function in_array;
use function is_array;
use function is_float;
use function is_int;
use function is_string;

/**
 * The plain text of inline content (C2-H-143): the text heading slugs, cross-reference text, task
 * labels and caption sequence keys are made from.
 *
 * @internal
 */
final class PlainText
{
    /**
     * C2-H-143: nodes with a fixed text; those that give none are fixed by type before any resolution.
     *
     * @var array<string, string>
     */
    private const FIXED = [
        'non_breaking_space' => "\u{00A0}",
        'soft_break' => ' ',
        'hard_break' => ' ',
        'footnote_ref' => '',
        'inline_footnote' => '',
        'xref' => '',
        'raw_inline' => '',
        'critic_comment' => '',
        'comment' => '',
        'citation_group' => '',
    ];

    /**
     * C2-H-143: nodes whose text is one field behind a prefix.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const FIELD = [
        'text' => ['value', ''],
        'code' => ['value', ''],
        'literal_inline' => ['value', ''],
        'math' => ['value', ''],
        'image' => ['alt', ''],
        'abbreviation' => ['key', ''],
        'mention' => ['target', '@'],
        'tag' => ['name', '#'],
    ];

    /**
     * The quote kinds, by their place in a glyph set.
     *
     * @var array<string, int>
     */
    private const QUOTE_AT = [
        'left_double_quote' => 0,
        'right_double_quote' => 1,
        'left_single_quote' => 2,
        'right_single_quote' => 3,
        'apostrophe' => 4,
    ];

    /**
     * How plain text writes smart punctuation; a render or an export sets it from its smartTypography and quote glyphs.
     *
     * @var array{0: string, 1: string, 2: string, 3: string, 4: string}|null
     */
    private static ?array $quotes = null;

    private static bool $smart = true;

    /**
     * Set while `written()` writes smart punctuation as its source.
     */
    private static bool $source = false;

    /**
     * Runs `$run` with plain text writing smart punctuation as a render with `$smart` and `$quotes` writes it
     * (C2-H-143: the glyph a node is written as; C2-H-078: its source while smart typography is off).
     *
     * @template T
     *
     * @param bool $smart
     * @param array{0: string, 1: string, 2: string, 3: string, 4: string}|null $quotes
     * @param \Closure(): T $run
     *
     * @return T
     */
    public static function withTextTypography(bool $smart, ?array $quotes, Closure $run): mixed
    {
        [$outerQuotes, $outerSmart] = [self::$quotes, self::$smart];
        self::$quotes = $smart ? $quotes : null;
        self::$smart = $smart;
        try {
            return $run();
        } finally {
            [self::$quotes, self::$smart] = [$outerQuotes, $outerSmart];
        }
    }

    /**
     * The quote glyphs plain text writes smart punctuation with in the current render, or null for each node's glyph.
     * An instance method over the typography state, which a context replaces (#6658, stage C2c).
     *
     * @return array{0: string, 1: string, 2: string, 3: string, 4: string}|null
     */
    public function textQuotes(): ?array
    {
        return self::$quotes;
    }

    /**
     * The plain text a render writes as generated text (cross-reference text, task names, index back-link names): the
     * source of smart punctuation while smart typography is off, as 0.1 wrote it. Ids and keys keep `of()`.
     *
     * @param array<\MarkupCarve\Carve\Node> $nodes
     *
     * @return string
     */
    public static function written(array $nodes): string
    {
        if (self::$smart || self::$source) {
            return self::of($nodes);
        }
        self::$source = true;
        try {
            return self::of($nodes);
        } finally {
            self::$source = false;
        }
    }

    /**
     * C2-X-075, C2-I-105: the glyph a smart punctuation node is written as under `$quotes`. A quote or the apostrophe
     * that carries the glyph of its kind takes that of `$quotes`; an authored glyph stays.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param array{0: string, 1: string, 2: string, 3: string, 4: string} $quotes
     *
     * @return string
     */
    public static function quotedGlyph(Node $node, array $quotes): string
    {
        $f = $node->f;
        $kind = $f['kind'] ?? null;
        $own = is_string($kind) ? Tables::SMART_GLYPHS[$kind] ?? null : null;
        $glyph = $f['glyph'] ?? $own ?? $f['source'] ?? '';
        if ($glyph !== $own) {
            return is_string($glyph) ? $glyph : self::str($glyph);
        }
        $at = self::QUOTE_AT[$kind] ?? null;

        return $at === null ? $glyph : $quotes[$at];
    }

    /**
     * C2-H-143: only nodes in the default arm take their children's plain text.
     *
     * @param string $type
     *
     * @return bool
     */
    public static function usesChildren(string $type): bool
    {
        return !isset(self::FIXED[$type]) && !isset(self::FIELD[$type])
            && !in_array($type, ['smart_punctuation', 'autolink', 'caption_number', 'ruby', 'symbol', 'inline_extension'], true);
    }

    /**
     * @param array<\MarkupCarve\Carve\Node|\MarkupCarve\Carve\Inline\InlineBuilder|\MarkupCarve\Carve\Ast\InlineContent> $nodes
     * @param array<string, string>|null $symbols Set for a caption key: a symbol gives the text the caption writes (C2-B-208).
     *
     * @return string
     */
    public static function of(array $nodes, ?array $symbols = null): string
    {
        $out = '';
        $typed = null;
        foreach ($nodes as $node) {
            // A typed parse closes some nodes as it pairs them while the rest of its content is still paired.
            $out .= match (true) {
                $node instanceof Node => self::node($node, $symbols),
                $node instanceof InlineBuilder => $node->plainText($symbols, self::$source, self::$quotes),
                $node instanceof Text => $node->value,
                default => ($typed ??= new WrittenPlainText(self::$source, self::$quotes, $symbols))->of([$node]),
            };
        }

        return $out;
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param array<string, string>|null $symbols
     *
     * @return string
     */
    public static function node(Node $node, ?array $symbols = null): string
    {
        $type = $node->type;
        $field = self::FIELD[$type] ?? null;
        if ($field !== null) {
            return $field[1] . self::str($node->f[$field[0]] ?? '');
        }
        if (isset(self::FIXED[$type])) {
            return self::FIXED[$type];
        }

        return match ($node->kind) {
            NodeType::SmartPunctuation, NodeType::Autolink, NodeType::CaptionNumber => self::derived($node),
            NodeType::Ruby => self::ruby($node, $symbols),
            NodeType::Symbol => self::symbol($node, $symbols),
            NodeType::InlineExtension => ($node->f['name'] ?? '') === 'index' ? '' : self::of($node->children ?? [], $symbols),
            default => self::of($node->children ?? [], $symbols),
        };
    }

    /**
     * @param \MarkupCarve\Carve\Node $node A smart punctuation, an autolink or a caption number.
     *
     * @return string
     */
    private static function derived(Node $node): string
    {
        $f = $node->f;

        return match ($node->kind) {
            NodeType::SmartPunctuation => match (true) {
                self::$source => self::str($f['source'] ?? ''),
                self::$quotes === null => self::str($f['glyph'] ?? $f['source'] ?? ''),
                default => self::quotedGlyph($node, self::$quotes),
            },
            NodeType::Autolink => self::str($f['text'] ?? $f['href'] ?? ''),
            default => is_int($f['n'] ?? null) ? (string)$f['n'] : '',
        };
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param array<string, string>|null $symbols
     *
     * @return string
     */
    private static function symbol(Node $node, ?array $symbols): string
    {
        if ($symbols === null) {
            return '';
        }
        $name = self::str($node->f['name'] ?? '');

        return $symbols[$name] ?? ':' . $name . ':';
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     * @param array<string, string>|null $symbols
     *
     * @return string
     */
    private static function ruby(Node $node, ?array $symbols): string
    {
        $out = '';
        $pairs = $node->f['pairs'] ?? [];
        foreach (is_array($pairs) ? $pairs : [] as $pair) {
            if (!$pair instanceof Node) {
                continue;
            }
            $base = self::of(self::nodes($pair->f['base'] ?? []), $symbols);
            $annotation = self::of(self::nodes($pair->f['annotation'] ?? []), $symbols);
            $out .= $base . '(' . $annotation . ')';
        }

        return $out;
    }

    /**
     * @param mixed $value
     *
     * @return array<\MarkupCarve\Carve\Node>
     */
    public static function nodes(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $v) {
            if ($v instanceof Node) {
                $out[] = $v;
            }
        }

        return $out;
    }

    /**
     * @param mixed $value
     *
     * @return string
     */
    public static function str(mixed $value): string
    {
        return is_string($value) ? $value : (is_int($value) || is_float($value) ? (string)$value : '');
    }
}
