<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use MarkupCarve\Carve\Ast\Attributed;
use MarkupCarve\Carve\Ast\Enum\XrefNamespace;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Ast\Generated\InlineExtension;
use MarkupCarve\Carve\Ast\Generated\Link;
use MarkupCarve\Carve\Ast\Generated\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Generated\RawBlock;
use MarkupCarve\Carve\Ast\Generated\RawInline;
use MarkupCarve\Carve\Ast\Generated\SnippetUse;
use MarkupCarve\Carve\Ast\Generated\Xref;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\AttributeParser;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Generated\Option\HeadingIds;
use MarkupCarve\Carve\Options;

/**
 * The `snippet-in-heading-id` fix: pins the id a heading had with its snippet value and moves the references to it.
 *
 * @internal
 */
final class HeadingIdFix
{
    /**
     * The inlines whose content is not heading text, so a snippet use inside them does not name the heading.
     *
     * @var array<string, true>
     */
    private const NO_HEADING_TEXT = [
        NodeType::FootnoteRef->value => true,
        NodeType::InlineFootnote->value => true,
        NodeType::Xref->value => true,
        NodeType::Symbol->value => true,
        NodeType::RawInline->value => true,
        NodeType::CriticComment->value => true,
        NodeType::Comment->value => true,
        NodeType::CitationGroup->value => true,
    ];

    /**
     * The generated id of each heading of the render view, by its start offset.
     *
     * @var array<int, string>
     */
    private array $generated = [];

    /**
     * Every id the render view holds or a raw block names.
     *
     * @var array<string, true>
     */
    private array $taken = [];

    /**
     * The stems of generated ids that carry a counter suffix.
     *
     * @var array<string, true>
     */
    private array $stems = [];

    /**
     * The nodes that reference a heading id, by that id.
     *
     * @var array<string, list<\MarkupCarve\Carve\Ast\Node>>
     */
    private array $refs = [];

    /**
     * The words of raw blocks and spans, decoded as fragments.
     *
     * @var array<string, true>
     */
    private array $raw = [];

    private function __construct(private string $source, private HeadingIds $mode)
    {
    }

    /**
     * @param string $source
     * @param array<string, mixed>|null $settings
     *
     * @return array<int, list<array{int, int, string}>>
     */
    public static function plans(string $source, ?array $settings): array
    {
        $requestedMode = $settings['headingIds'] ?? null;
        $mode = Options::from(['headingIds' => is_string($requestedMode) ? $requestedMode : HeadingIds::KeepCase->value])->headingIds;
        if ($mode === HeadingIds::Off) {
            return [];
        }
        $options = (new CliOptions(
            ['headingIds' => $mode->value] + array_intersect_key($settings ?? [], ['extensions' => true]),
            CliOptions::RENDER,
        ))->options;
        $authored = self::nodes(Carve::parseWithLayout($source, $options)->tree);
        // The headings of an included file take ids too, and this pass does not read them.
        foreach ($authored as $node) {
            if ($node instanceof IncludeNode || self::hidesFragment($node)) {
                return [];
            }
        }
        $fix = new self($source, $mode);
        $fix->idFacts(self::nodes(Carve::renderView($source, $options)->tree()));
        $fix->referenceFacts($authored);
        if ($settings === null && array_diff(array_keys($fix->refs), array_keys($fix->taken)) !== []) {
            return [];
        }
        $plans = [];
        foreach ($authored as $node) {
            $plan = $node instanceof Heading ? $fix->headingPlan($node) : null;
            if ($plan !== null) {
                $plans[$plan[0]] = $plan[1];
            }
        }

        return $plans;
    }

    /**
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private static function nodes(Document $root): array
    {
        return iterator_to_array((new NodeWalker($root))->walk(), false);
    }

    private static function hidesFragment(Node $node): bool
    {
        return ($node instanceof RawBlock || $node instanceof RawInline)
            && preg_match('/=\s*["\']?\s*&|#[^\s"\'<>]*&/', $node->value) === 1;
    }

    private static function position(Node $node): ?Position
    {
        $pos = property_exists($node, 'pos') ? $node->pos : null;

        return $pos instanceof Position ? $pos : null;
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes
     */
    private function idFacts(array $nodes): void
    {
        foreach ($nodes as $node) {
            $id = $node instanceof Attributed ? $node->attributes()?->id : null;
            if ($id !== null) {
                $this->taken[$id] = true;
            }
            if ($node instanceof RawBlock || $node instanceof RawInline) {
                preg_match_all('/(?<![\w-])id\s*=\s*["\']?([^\s"\'<>]+)/i', $node->value, $matches);
                $this->taken += array_fill_keys($matches[1], true);
            }
            $start = self::position($node)?->startOffset;
            if (!$node instanceof Heading || $node->generatedId === null || $start === null) {
                continue;
            }
            $this->generated[$start] = $node->generatedId;
            $this->taken[$node->generatedId] = true;
            $base = $this->stem($node->generatedId);
            if ($base !== null) {
                $this->stems[$base] = true;
            }
        }
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes
     */
    private function referenceFacts(array $nodes): void
    {
        foreach ($nodes as $node) {
            $id = $this->referenceId($node);
            if ($id !== null) {
                $this->refs[$id][] = $node;
            }
            if ($node instanceof RawBlock || $node instanceof RawInline) {
                preg_match_all('~[^\s"\'`<>=#()[\]{},;:&./?!\\\\]+~', $node->value, $matches);
                foreach ($matches[0] as $word) {
                    $this->raw[$this->decoded($word)] = true;
                }
            }
        }
    }

    /**
     * @return array{int, list<array{int, int, string}>}|null
     */
    private function headingPlan(Heading $node): ?array
    {
        $use = $node->attrs?->id === null ? $this->firstSnippetUse($node) : null;
        $useStart = $use === null ? null : self::position($use)?->startOffset;
        $start = self::position($node)?->startOffset;
        $old = $start === null ? null : $this->generated[$start] ?? null;
        if ($useStart === null || $old === null || isset($this->raw[$old])) {
            return null;
        }
        $id = $this->pinnedId($node, $old);
        $line = $id === null ? null : $this->insertion($node, $id);
        if ($id === null || $line === null) {
            return null;
        }
        $edits = [$line];
        foreach ($this->refs[$old] ?? [] as $ref) {
            if ($ref instanceof Link && $ref->refForm !== null) {
                continue;
            }
            $edit = $this->referenceEdit($ref, $old, $id);
            if ($edit === null) {
                return null;
            }
            $edits[] = $edit;
        }
        $this->taken[$id] = true;

        return [$useStart, $edits];
    }

    /**
     * The id the heading's text without its snippet values gives, when no other id or reference stands in its way.
     */
    private function pinnedId(Heading $node, string $old): ?string
    {
        $plain = trim(Carve::plainText(self::nodeList($node->children)));
        $base = $this->stem($old);
        if (preg_match('/[\p{L}\p{N}]/u', $plain) !== 1 || isset($this->stems[$old]) || $base !== null && isset($this->taken[$base])) {
            return null;
        }
        $id = (string)Carve::headingId($plain, $this->mode);

        return isset($this->taken[$id]) && $id !== $old ? null : $id;
    }

    /**
     * @param array<mixed> $children
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private static function nodeList(array $children): array
    {
        return array_values(array_filter($children, static fn ($child): bool => $child instanceof Node));
    }

    /**
     * The snippet use that comes first in the heading's own text.
     */
    private function firstSnippetUse(Heading $heading): ?SnippetUse
    {
        $first = null;
        $firstStart = null;
        $pending = self::nodeList($heading->children);
        while ($pending !== []) {
            $node = array_pop($pending);
            if (isset(self::NO_HEADING_TEXT[$node->type()->value]) || ($node instanceof InlineExtension && $node->name === 'index')) {
                continue;
            }
            $start = self::position($node)?->startOffset;
            if ($node instanceof SnippetUse && $start !== null && ($firstStart === null || $start < $firstStart)) {
                $first = $node;
                $firstStart = $start;
            }
            if (property_exists($node, 'children') && is_array($node->children)) {
                array_push($pending, ...self::nodeList($node->children));
            }
        }

        return $first;
    }

    private function stem(string $id): ?string
    {
        return preg_match('/^(.+)-\d+$/', $id, $match) === 1 ? $match[1] : null;
    }

    private function decoded(string $fragment): string
    {
        if (preg_match('/%(?![0-9A-Fa-f]{2})/', $fragment) === 1) {
            return $fragment;
        }
        $decoded = rawurldecode($fragment);

        return mb_check_encoding($decoded, 'UTF-8') ? $decoded : $fragment;
    }

    private function referenceId(Node $node): ?string
    {
        if ($node instanceof Xref) {
            return $node->namespace === XrefNamespace::Heading ? $node->key : null;
        }
        $href = $node instanceof Link || $node instanceof LinkReferenceDefinition ? $node->href : null;

        return is_string($href) && str_starts_with($href, '#') ? $this->decoded(explode(':~:', substr($href, 1))[0]) : null;
    }

    private function idBlock(string $id): ?string
    {
        foreach (['{#' . $id . '}', '{id="' . $id . '"}'] as $block) {
            if (AttributeParser::read($block, 0, strlen($block), new Attrs()) === strlen($block)) {
                return $block;
            }
        }

        return null;
    }

    /**
     * @return array{int, int, string}|null
     */
    private function insertion(Heading $heading, string $id): ?array
    {
        $block = $this->idBlock($id);
        if ($block === null) {
            return null;
        }
        $first = null;
        foreach (self::nodeList($heading->children) as $child) {
            $first = self::position($child)?->startOffset;
            if ($first !== null) {
                break;
            }
        }
        if ($first === null) {
            return null;
        }
        $source = $this->source;
        $lineStart = $first === 0 ? false : strrpos($source, "\n", $first - strlen($source) - 1);
        $lineStart = $lineStart === false ? 0 : $lineStart + 1;
        $before = substr($source, $lineStart, $first - $lineStart);
        if (preg_match('/(?:={1,6}|#{1,6})[ \t]+$/', $before, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }
        $lead = substr($before, 0, $match[0][1]);
        $at = $lineStart + strlen($lead);
        $eol = $lineStart >= 2 && $source[$lineStart - 2] === "\r" ? "\r\n" : "\n";

        return [$at, $at, $block . $eol . preg_replace('/[^>\s]/', ' ', $lead)];
    }

    /**
     * The literal fragment at the destination of a reference definition, after its label.
     */
    private function definitionFragment(string $part, string $old): int|false
    {
        if (preg_match('/\]:[ \t]*<?/', $part, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return false;
        }
        $index = $match[0][1] + strlen($match[0][0]);
        $next = $part[$index + strlen($old)] ?? '';

        return str_starts_with(substr($part, $index), $old) && in_array($next, ['', ' ', "\t", "\n", "\r", '>'], true)
            ? $index
            : false;
    }

    /**
     * @return array{int, int, string}|null
     */
    private function referenceEdit(Node $node, string $oldId, string $id): ?array
    {
        $pos = self::position($node);
        if ($pos === null) {
            return null;
        }
        $old = '#' . $oldId;
        $part = substr($this->source, $pos->startOffset, $pos->endOffset - $pos->startOffset);
        $definition = $node instanceof LinkReferenceDefinition;
        $needle = match (true) {
            $node instanceof Xref => '</' . $old . '>',
            $node instanceof Link => '](' . $old,
            default => $old,
        };
        $index = $definition ? $this->definitionFragment($part, $old) : strpos($part, $needle);
        if ($index === false || strpos($part, $needle, $index + strlen($needle)) !== false) {
            return null;
        }
        if ($node instanceof Link && !in_array($part[$index + strlen($needle)] ?? '', [')', ' ', "\t"], true)) {
            return null;
        }
        $at = $pos->startOffset + $index + ($definition ? 0 : 2);

        return [$at, $at + strlen($old), '#' . $id];
    }
}
