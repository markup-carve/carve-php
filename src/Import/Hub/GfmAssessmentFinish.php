<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use MarkupCarve\Carve\Diagnostics\Diagnostic;

/**
 * carve-js `finishGfmAssessments` (carve#7059): an assessment stays `preserved` only when the imported tree holds as
 * many nodes of its type as the input had constructs, no finding names an element it is read from, no writer loss
 * names its node and its destination was not denied.
 *
 * @phpstan-type Context array{flagged: array<string, true>, other: array<string, true>, denied: bool,
 *   writer: array{array<string, true>, bool}, unverified: array<string, true>, verified: array<int, true>}
 *
 * @internal
 */
final class GfmAssessmentFinish
{
    /**
     * @var array<string, string>
     */
    public const NODES = [
        'atxHeading' => 'heading',
        'setextHeading' => 'heading',
        'blockQuote' => 'block_quote',
        'listOrdered' => 'list',
        'listUnordered' => 'list',
        'codeFenced' => 'code_block',
        'codeIndented' => 'code_block',
        'thematicBreak' => 'thematic_break',
        'htmlFlow' => 'raw_block',
        'table' => 'table',
        'mathFlow' => 'math',
        'gfmFootnoteDefinition' => 'footnote',
        'yaml' => 'frontmatter',
        'toml' => 'frontmatter',
        'directiveContainer' => 'div',
        'strong' => 'strong',
        'emphasis' => 'emphasis',
        'strikethrough' => 'delete',
        'codeText' => 'code',
        'link' => 'link',
        'image' => 'image',
        'autolink' => 'link',
        'literalAutolink' => 'link',
        'hardBreakEscape' => 'hard_break',
        'hardBreakTrailing' => 'hard_break',
        'htmlText' => 'raw_inline',
        'mathText' => 'math',
        'gfmFootnoteCall' => 'footnote_ref',
    ];

    /**
     * @var array<string, array<string>>
     */
    private const NODE_ELEMENTS = [
        'admonition' => ['blockquote', 'aside'],
        'heading' => ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'],
        'block_quote' => ['blockquote'],
        'list' => ['ul', 'ol', 'li', 'input'],
        'definition_list' => ['dl', 'dt', 'dd'],
        'code_block' => ['pre'],
        'thematic_break' => ['hr'],
        'table' => ['table', 'thead', 'tbody', 'tr', 'th', 'td'],
        'div' => ['div'],
        'footnote' => ['section'],
        'strong' => ['strong'],
        'emphasis' => ['em'],
        'delete' => ['del'],
        'insert' => ['ins'],
        'highlight' => ['mark'],
        'superscript' => ['sup'],
        'subscript' => ['sub'],
        'code' => ['code'],
        'link' => ['a'],
        'image' => ['img'],
        'span' => ['span'],
        'hard_break' => ['br'],
        'footnote_ref' => ['a', 'sup'],
    ];

    /**
     * Constructs that keep their node unless a finding names it; others can flatten without one (image alt text).
     *
     * @var array<string, true>
     */
    private const DIRECT = [
        'paragraph' => true,
        'strong' => true,
        'emphasis' => true,
        'strikethrough' => true,
        'codeText' => true,
        'link' => true,
        'autolink' => true,
        'literalAutolink' => true,
        'hardBreakEscape' => true,
        'hardBreakTrailing' => true,
        'definition' => true,
    ];

    /**
     * @var array<string, true>
     */
    private const WRITER_LOSSES = ['writer-refused' => true, 'structure-unspellable' => true, 'field-unspellable' => true];

    /**
     * @var array<string, string>
     */
    private static array $codes = [];

    /**
     * @param array<array{type: string, line: int, parent: int|null, denied?: bool, url?: string|null}> $entries
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     * @param string $document The imported tree as JSON.
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public static function finish(array $entries, array $diagnostics, string $document): array
    {
        if ($entries === []) {
            return [];
        }
        $types = array_count_values(array_column($entries, 'type'));
        $direct = array_diff_key($types, self::DIRECT) === [];
        $degraded = $diagnostics !== [] || !$direct ? self::degraded($entries, $types, $diagnostics, $document, $direct) : [];
        $templates = [];
        $out = [];
        foreach ($entries as $index => $entry) {
            $type = $entry['type'];
            $template = isset($degraded[$index]) || isset($entry['denied'])
                ? self::template($type, $degraded[$index] ?? null, $entry['denied'] ?? false)
                : $templates[$type] ??= self::template($type, null, false);
            $out[] = new Diagnostic(
                $template[0],
                $template[1],
                'import-assessment',
                $template[2],
                null,
                -1,
                -1,
                null,
                $type,
                null,
                $entry['line'],
                $template[3],
                $template[4],
            );
        }

        return $out;
    }

    /**
     * @param string $type
     * @param string|null $degraded Why the tree leaves the construct unconfirmed.
     * @param bool $denied A definition whose destination is denied.
     *
     * @return array{string, string, string, string, string} Code, severity, message, fidelity and confidence.
     */
    private static function template(string $type, ?string $degraded, bool $denied): array
    {
        $code = self::$codes[$type] ??= 'markdown-' . strtolower((string)preg_replace('/[A-Z]/', '-$0', $type));
        if ($degraded !== null) {
            return [$code, 'warning', $degraded, 'degraded', 'inferred'];
        }
        if ($type === 'definition' && $denied) {
            return [$code, 'warning', 'Denied URL scheme in reference definition', 'dropped', 'exact'];
        }
        $fidelity = $type === 'autolink' || $type === 'literalAutolink' || $type === 'definition' ? 'normalized' : 'preserved';

        return [$code, 'info', $type . ' assessed during GFM import', $fidelity, 'exact'];
    }

    /**
     * By entry index, the message of each assessment the tree leaves unconfirmed, and of each paragraph that holds one.
     *
     * @param array<array{type: string, line: int, parent: int|null, url?: string|null}> $entries
     * @param array<string, int> $types How many entries each type has.
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     * @param string $document
     * @param bool $direct
     *
     * @return array<int, string>
     */
    private static function degraded(array $entries, array $types, array $diagnostics, string $document, bool $direct): array
    {
        [$flagged, $other, $denied] = self::findings($diagnostics);
        $census = new GfmCensus($document);
        $context = [
            'flagged' => $flagged,
            'other' => $other,
            'denied' => $denied,
            'writer' => $census->writerLossNodes($diagnostics, self::WRITER_LOSSES),
            'unverified' => $direct ? [] : self::unverified($types, $census),
            'verified' => $denied ? self::verifiedDestinations($entries, $census) : [],
        ];
        $bad = [];
        $each = [];
        foreach (array_keys($types) as $type) {
            if ($type === 'definition') {
                continue;
            }
            if ($denied && self::destinationNode($type)) {
                $each[$type] = true;
            } elseif (self::unconfirmed(-1, ['type' => $type], $context)) {
                $bad[$type] = true;
            }
        }
        if ($bad === [] && $each === []) {
            return [];
        }
        $degraded = [];
        foreach ($entries as $index => $entry) {
            $type = $entry['type'];
            if (isset($bad[$type]) || (isset($each[$type]) && self::unconfirmed($index, $entry, $context))) {
                $degraded[$index] = $type . ' could not be verified during GFM import';
                if ($entry['parent'] !== null) {
                    $degraded[$entry['parent']] = 'paragraph contains a construct that could not be verified during GFM import';
                }
            }
        }

        return $degraded;
    }

    /**
     * Whether the construct's own destination can confirm or refuse it.
     */
    private static function destinationNode(string $type): bool
    {
        $node = self::NODES[$type] ?? null;

        return $node === 'link' || $node === 'image' || $node === 'footnote_ref';
    }

    /**
     * The elements findings name, those of findings other than a denied destination, and whether one was denied.
     *
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return array{array<string, true>, array<string, true>, bool}
     */
    private static function findings(array $diagnostics): array
    {
        $flagged = [];
        $other = [];
        $denied = false;
        foreach ($diagnostics as $diagnostic) {
            $isDenied = $diagnostic->code === 'import-destination-denied';
            $denied = $denied || $isDenied;
            if ($diagnostic->foreignType !== null) {
                $flagged[$diagnostic->foreignType] = true;
                if (!$isDenied) {
                    $other[$diagnostic->foreignType] = true;
                }
            }
        }

        return [$flagged, $other, $denied];
    }

    /**
     * carve-js `assessOne`: whether the tree leaves the construct unconfirmed.
     *
     * @phpstan-param Context $context
     *
     * @param int $index
     * @param array{type: string, url?: string|null} $entry
     * @param array $context
     */
    private static function unconfirmed(int $index, array $entry, array $context): bool
    {
        $node = self::node($entry['type']) ?? '';
        $element = $node === 'link' || $node === 'footnote_ref' ? 'a' : ($node === 'image' ? 'img' : null);
        $directVerified = isset($context['verified'][$index]) && $element !== null && !isset($context['other'][$element]);
        if ($context['denied'] && array_key_exists('url', $entry) && $entry['url'] === null) {
            return true;
        }
        if ($context['writer'][1] || isset($context['writer'][0][$node])) {
            return true;
        }
        if ($directVerified) {
            return false;
        }
        foreach (self::NODE_ELEMENTS[$node] ?? [] as $name) {
            if (isset($context['flagged'][$name])) {
                return true;
            }
        }

        return isset($context['unverified'][$node]);
    }

    private static function node(string $type): ?string
    {
        return $type === 'paragraph' ? 'paragraph' : (self::NODES[$type] ?? null);
    }

    private static function group(string $node): string
    {
        return $node === 'block_quote' || $node === 'div' ? 'admonition-host' : $node;
    }

    /**
     * The node types whose count in the tree differs from the count of constructs that import as them.
     *
     * @param array<string, int> $types
     * @param \MarkupCarve\Carve\Import\Hub\GfmCensus $census
     *
     * @return array<string, true>
     */
    private static function unverified(array $types, GfmCensus $census): array
    {
        $expected = [];
        foreach ($types as $type => $count) {
            $node = self::node((string)$type);
            if ($node !== null && $node !== 'paragraph') {
                $group = self::group($node);
                $expected[$group] = ($expected[$group] ?? 0) + $count;
            }
        }
        $failures = [];
        foreach ($expected as $group => $count) {
            $actual = match ($group) {
                'admonition-host' => $census->count('block_quote') + $census->count('div') + $census->count('admonition'),
                'link' => $census->count('link') + $census->count('autolink'),
                default => $census->count($group),
            };
            if ($actual !== $count) {
                $failures[$group] = true;
            }
        }
        $nodes = [];
        foreach (array_keys($types) as $type) {
            $node = self::node((string)$type);
            if ($node !== null && isset($failures[self::group($node)])) {
                $nodes[$node] = true;
            }
        }

        return $nodes;
    }

    /**
     * The entries whose destination the tree holds at least as often as the input points to it.
     *
     * @param array<array{type: string, url?: string|null}> $entries
     * @param \MarkupCarve\Carve\Import\Hub\GfmCensus $census
     *
     * @return array<int, true>
     */
    private static function verifiedDestinations(array $entries, GfmCensus $census): array
    {
        $expected = [];
        foreach ($entries as $entry) {
            $node = self::node($entry['type']);
            if ($node !== null && isset($entry['url'])) {
                $key = $node . "\0" . $entry['url'];
                $expected[$key] = ($expected[$key] ?? 0) + 1;
            }
        }
        $verified = [];
        foreach ($entries as $index => $entry) {
            $node = self::node($entry['type']);
            if ($node !== null && isset($entry['url'])) {
                $key = $node . "\0" . $entry['url'];
                if ($census->destinations($key) >= $expected[$key]) {
                    $verified[$index] = true;
                }
            }
        }

        return $verified;
    }
}
