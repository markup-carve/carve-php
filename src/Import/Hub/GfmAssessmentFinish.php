<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Confidence;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\Fidelity;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;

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
    private array $codes = [];

    /**
     * @param array<array{type: string, line: int, parent: int|null, denied?: bool, url?: string|null}> $entries
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     * @param \MarkupCarve\Carve\Ast\Node\Document $document The imported tree.
     * @param string $json The imported tree as JSON, for the pointers of writer losses.
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function finish(array $entries, array $diagnostics, Document $document, string $json): array
    {
        if ($entries === []) {
            return [];
        }
        $types = array_count_values(array_column($entries, 'type'));
        $direct = array_diff_key($types, self::DIRECT) === [];
        $degraded = $diagnostics !== [] || !$direct
            ? $this->degraded($entries, $types, $diagnostics, new GfmCensus($document, $json), $direct)
            : [];
        $templates = [];
        $out = [];
        foreach ($entries as $index => $entry) {
            $type = $entry['type'];
            $template = isset($degraded[$index]) || isset($entry['denied'])
                ? $this->template($type, $degraded[$index] ?? null, $entry['denied'] ?? false)
                : $templates[$type] ??= $this->template($type, null, false);
            $out[] = new Diagnostic(
                new RecordCode(
                    $template->code,
                ),
                $template->severity,
                Channel::ImportAssessment,
                $template->message,
                null,
                null,
                null,
                $type,
                null,
                $entry['line'],
                $template->fidelity,
                $template->confidence,
            );
        }

        return $out;
    }

    /**
     * @param string $type
     * @param string|null $degraded Why the tree leaves the construct unconfirmed.
     * @param bool $denied A definition whose destination is denied.
     */
    private function template(string $type, ?string $degraded, bool $denied): AssessmentTemplate
    {
        $code = $this->codes[$type] ??= 'markdown-' . strtolower((string)preg_replace('/[A-Z]/', '-$0', $type));
        if ($degraded !== null) {
            return new AssessmentTemplate($code, Severity::Warning, $degraded, Fidelity::Degraded, Confidence::Inferred);
        }
        if ($type === 'definition' && $denied) {
            $message = 'Denied URL scheme in reference definition';

            return new AssessmentTemplate($code, Severity::Warning, $message, Fidelity::Dropped, Confidence::Exact);
        }
        $normalized = $type === 'autolink' || $type === 'literalAutolink' || $type === 'definition';
        $fidelity = $normalized ? Fidelity::Normalized : Fidelity::Preserved;

        return new AssessmentTemplate($code, Severity::Info, $type . ' assessed during GFM import', $fidelity, Confidence::Exact);
    }

    /**
     * By entry index, the message of each assessment the tree leaves unconfirmed, and of each paragraph that holds one.
     *
     * @param array<array{type: string, line: int, parent: int|null, url?: string|null}> $entries
     * @param array<string, int> $types How many entries each type has.
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     * @param \MarkupCarve\Carve\Import\Hub\GfmCensus $census
     * @param bool $direct
     *
     * @return array<int, string>
     */
    private function degraded(array $entries, array $types, array $diagnostics, GfmCensus $census, bool $direct): array
    {
        [$flagged, $other, $denied] = $this->findings($diagnostics);
        $context = [
            'flagged' => $flagged,
            'other' => $other,
            'denied' => $denied,
            'writer' => $census->writerLossNodes($diagnostics, self::WRITER_LOSSES),
            'unverified' => $direct ? [] : $this->unverified($types, $census),
            'verified' => $denied ? $this->verifiedDestinations($entries, $census) : [],
        ];
        $bad = [];
        $each = [];
        foreach (array_keys($types) as $type) {
            if ($type === 'definition') {
                continue;
            }
            if ($denied && $this->destinationNode($type)) {
                $each[$type] = true;
            } elseif ($this->unconfirmed(-1, ['type' => $type], $context)) {
                $bad[$type] = true;
            }
        }
        if ($bad === [] && $each === []) {
            return [];
        }
        $degraded = [];
        foreach ($entries as $index => $entry) {
            $type = $entry['type'];
            if (isset($bad[$type]) || (isset($each[$type]) && $this->unconfirmed($index, $entry, $context))) {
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
    private function destinationNode(string $type): bool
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
    private function findings(array $diagnostics): array
    {
        $flagged = [];
        $other = [];
        $denied = false;
        foreach ($diagnostics as $diagnostic) {
            $isDenied = $diagnostic->code->value === 'import-destination-denied';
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
    private function unconfirmed(int $index, array $entry, array $context): bool
    {
        $node = $this->node($entry['type']) ?? '';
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

    private function node(string $type): ?string
    {
        return $type === 'paragraph' ? 'paragraph' : (self::NODES[$type] ?? null);
    }

    private function group(string $node): string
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
    private function unverified(array $types, GfmCensus $census): array
    {
        $expected = [];
        foreach ($types as $type => $count) {
            $node = $this->node((string)$type);
            if ($node !== null && $node !== 'paragraph') {
                $group = $this->group($node);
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
            $node = $this->node((string)$type);
            if ($node !== null && isset($failures[$this->group($node)])) {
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
    private function verifiedDestinations(array $entries, GfmCensus $census): array
    {
        $expected = [];
        foreach ($entries as $entry) {
            $node = $this->node($entry['type']);
            if ($node !== null && isset($entry['url'])) {
                $key = $node . "\0" . $entry['url'];
                $expected[$key] = ($expected[$key] ?? 0) + 1;
            }
        }
        $verified = [];
        foreach ($entries as $index => $entry) {
            $node = $this->node($entry['type']);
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
