<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Generated\Option\ImportFormat;
use MarkupCarve\Carve\Import\HtmlNode;
use MarkupCarve\Carve\Json\TreeEncoder;
use Throwable;

/**
 * The balanced 0.1 Markdown comments that carry an admonition through GFM's HTML bridge (carve#7217).
 *
 * @internal
 */
final class GfmAdmonitionCarriers
{
    /**
     * @var string
     */
    private const SLOT = 'data-carve-gfm-carrier';

    /**
     * @param array{fields: array<string, array<string, mixed>>, hasRaw: bool} $state
     */
    public static function consumedAll(array $state): bool
    {
        return $state['fields'] !== [] && !$state['hasRaw'];
    }

    /**
     * @param \MarkupCarve\Carve\Import\HtmlNode $root
     * @param \MarkupCarve\Carve\Import\Hub\RawPlaceholders $raw
     * @param string $input
     * @param \MarkupCarve\Carve\Generated\Option\ImportFormat $format
     *
     * @return array{fields: array<string, array<string, mixed>>, hasRaw: bool}
     */
    public static function prepare(HtmlNode $root, RawPlaceholders $raw, ImportFormat $format, string $input): array
    {
        if ($format !== ImportFormat::Gfm || !str_contains($input, '<!-- carve:')) {
            return ['fields' => [], 'hasRaw' => true];
        }
        $token = 'CARVECARRIER';
        while (str_contains($input, $token)) {
            $token .= 'X';
        }
        $fields = [];
        $parsed = [];
        $hasRaw = false;
        $pending = [$root];
        while ($pending !== []) {
            $host = array_pop($pending);
            self::pairSiblings($host->children, $host, $raw, $fields, $token, $parsed);
            foreach ($host->children as $child) {
                if ($child->isElement()) {
                    $pending[] = $child;
                } elseif ($child->isComment() && $raw->fromCommentData($child->name) !== null) {
                    $hasRaw = true;
                }
            }
        }

        return ['fields' => $fields, 'hasRaw' => $hasRaw];
    }

    /**
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     * @param \MarkupCarve\Carve\Import\HtmlNode $host
     * @param \MarkupCarve\Carve\Import\Hub\RawPlaceholders $raw
     * @param array<string, array<string, mixed>> $fields
     * @param string $token
     * @param array<string, array<string, mixed>|null> $parsed
     */
    private static function pairSiblings(
        array &$nodes,
        HtmlNode $host,
        RawPlaceholders $raw,
        array &$fields,
        string $token,
        array &$parsed,
    ): void {
        $elements = self::pairable($nodes, $raw, $parsed);
        if ($elements === []) {
            return;
        }
        $result = [];
        $open = [];
        foreach ($nodes as $node) {
            $marker = self::marker($node, $raw);
            $template = $elements[spl_object_id($node)] ?? null;
            if ($marker !== null && $template !== null) {
                $parent = end($open);
                if ($parent !== false) {
                    self::applyPreludes($template, $parent->children, $raw, $marker, $parsed);
                } else {
                    self::applyPreludes($template, $result, $raw, $marker, $parsed);
                }
                $open[] = new GfmAdmonitionFrame($marker, $template);

                continue;
            }
            $top = end($open);
            if ($top !== false && self::closes($marker, $top->marker)) {
                $frame = array_pop($open);
                if ($frame === null) {
                    continue;
                }
                $element = $frame->template['element'];
                foreach ($frame->children as $child) {
                    $element->append($child);
                }
                $key = $token . count($fields);
                $fields[$key] = $frame->template['fields'];
                $element->attrs[self::SLOT] = $key;
                $node = $element;
            }
            $top = end($open);
            if ($top !== false) {
                $top->children[] = $node;
            } else {
                $node->parent = $host;
                $result[] = $node;
            }
        }
        $nodes = $result;
    }

    /**
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     * @param \MarkupCarve\Carve\Import\Hub\RawPlaceholders $raw
     * @param array<string, array<string, mixed>|null> $parsed
     *
     * @return array<int, array{element: \MarkupCarve\Carve\Import\HtmlNode, fields: array<string, mixed>}>
     */
    private static function pairable(array $nodes, RawPlaceholders $raw, array &$parsed): array
    {
        $open = [];
        $elements = [];
        foreach ($nodes as $node) {
            $found = self::marker($node, $raw);
            if ($found === null) {
                continue;
            }
            if (!$found['closer']) {
                $fields = self::parsedFields($found, [], $parsed);
                if ($fields === null) {
                    continue;
                }
                $top = end($open);
                if ($top !== false && $found['width'] <= $top['width']) {
                    return [];
                }
                $kind = $fields['kind'] ?? null;
                if (!is_string($kind)) {
                    continue;
                }
                $open[] = $found;
                $elements[spl_object_id($node)] = [
                    'element' => new HtmlNode(HtmlNode::ELEMENT, 'aside', ['class' => 'admonition ' . $kind]),
                    'fields' => $fields,
                ];

                continue;
            }
            $top = end($open);
            if (self::closes($found, $top === false ? null : $top)) {
                array_pop($open);
            } elseif ($top !== false) {
                return [];
            }
        }

        return $open === [] ? $elements : [];
    }

    /**
     * @param array{payload: string, width: int, closer: bool}|null $found
     * @param array{payload: string, width: int, closer: bool}|null $top
     */
    private static function closes(?array $found, ?array $top): bool
    {
        return $found !== null && $top !== null && $found['closer'] && $found['width'] === $top['width'];
    }

    /**
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     * @param \MarkupCarve\Carve\Import\Hub\RawPlaceholders $raw
     *
     * @return array{payload: string, width: int, closer: bool}|null
     */
    private static function marker(HtmlNode $node, RawPlaceholders $raw): ?array
    {
        $payload = self::payload($node, $raw);
        if ($payload === null || preg_match('/^(:{3,})(?: (.*))?$/', $payload, $m) !== 1) {
            return null;
        }

        return ['payload' => $payload, 'width' => strlen($m[1]), 'closer' => !isset($m[2])];
    }

    /**
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     * @param \MarkupCarve\Carve\Import\Hub\RawPlaceholders $raw
     */
    private static function payload(HtmlNode $node, RawPlaceholders $raw): ?string
    {
        $kept = $node->isComment() ? $raw->fromCommentData($node->name) : null;
        if (
            $kept === null || $kept['format'] !== 'html'
            || preg_match('/^[ \t]*<!-- carve: ([^\r\n]*?) -->[ \t]*$/', $kept['value'], $m) !== 1
        ) {
            return null;
        }

        return preg_replace('/--(\\\\*)\\\\>/', '--$1>', $m[1]) ?? $m[1];
    }

    /**
     * @param array{payload: string, width: int, closer: bool} $marker
     * @param array<string> $preludes
     * @param array<string, array<string, mixed>|null> $cache
     *
     * @return array<string, mixed>|null
     */
    private static function parsedFields(array $marker, array $preludes, array &$cache): ?array
    {
        $source = ($preludes === [] ? '' : implode("\n", $preludes) . "\n")
            . $marker['payload'] . "\n%%\n" . str_repeat(':', $marker['width']) . "\n";
        if (array_key_exists($source, $cache)) {
            return $cache[$source];
        }
        try {
            $tree = (new TreeEncoder())->encode(Engine::parse($source), null);
        } catch (Throwable) {
            return $cache[$source] = null;
        }
        $blocks = $tree['children'] ?? null;
        if (!is_array($blocks) || count($blocks) !== 1 || !is_array($blocks[0] ?? null)) {
            return $cache[$source] = null;
        }
        if (($blocks[0]['type'] ?? null) !== 'admonition') {
            return $cache[$source] = null;
        }
        $fields = [];
        foreach ($blocks[0] as $key => $value) {
            if (!is_string($key)) {
                return $cache[$source] = null;
            }
            $fields[$key] = $value;
        }

        return $cache[$source] = $fields;
    }

    /**
     * @param array{element: \MarkupCarve\Carve\Import\HtmlNode, fields: array<string, mixed>} $template
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $siblings
     * @param \MarkupCarve\Carve\Import\Hub\RawPlaceholders $raw
     * @param array{payload: string, width: int, closer: bool} $marker
     * @param array<string, array<string, mixed>|null> $parsed
     */
    private static function applyPreludes(array &$template, array &$siblings, RawPlaceholders $raw, array $marker, array &$parsed): void
    {
        $preludes = [];
        $at = count($siblings) - 1;
        while ($at >= 0) {
            $node = $siblings[$at];
            if ($node->isText() && preg_match('/^[ \t]*(?:\r?\n|\r)?[ \t]*$/', $node->name) === 1) {
                $at--;

                continue;
            }
            $carried = self::payload($node, $raw);
            if ($carried === null || preg_match('/^\{[^{}\r\n]*\}$/', $carried) !== 1) {
                break;
            }
            array_unshift($preludes, $carried);
            $at--;
        }
        if ($preludes === []) {
            return;
        }
        $fields = self::parsedFields($marker, $preludes, $parsed);
        if ($fields === null || !isset($fields['attrs'])) {
            return;
        }
        $template['fields'] = $fields;
        array_splice($siblings, $at + 1);
    }

    /**
     * @param array<mixed> $nodes
     * @param array<string, array<string, mixed>> $fields
     */
    public static function restoreFields(array &$nodes, array $fields): void
    {
        if ($fields === []) {
            return;
        }
        foreach ($nodes as &$node) {
            if (!is_array($node)) {
                continue;
            }
            if (($node['type'] ?? null) === 'admonition') {
                self::restoreNode($node, $fields);
            }
            if (is_array($node['children'] ?? null)) {
                self::restoreFields($node['children'], $fields);
            }
        }
        unset($node);
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, array<string, mixed>> $fields
     */
    private static function restoreNode(array &$node, array $fields): void
    {
        $key = null;
        $attrs = $node['attrs'] ?? null;
        $entries = is_array($attrs) ? ($attrs['keyValues'] ?? null) : null;
        foreach (is_array($entries) ? $entries : [] as $entry) {
            if (is_array($entry) && ($entry[0] ?? null) === self::SLOT && is_string($entry[1] ?? null)) {
                $key = $entry[1];

                break;
            }
        }
        $saved = $key === null ? null : ($fields[$key] ?? null);
        if ($saved === null) {
            return;
        }
        self::dropFallbacks($node, $saved);
        $node['kind'] = $saved['kind'];
        foreach (['title', 'groupLabel', 'attrs'] as $field) {
            if (!isset($saved[$field])) {
                unset($node[$field]);

                continue;
            }
            $node[$field] = $field === 'title' ? self::withoutPositions($saved[$field]) : $saved[$field];
        }
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $saved
     */
    private static function dropFallbacks(array &$node, array $saved): void
    {
        $remaining = (int)isset($saved['title']) + (int)isset($saved['groupLabel']);
        $children = $node['children'] ?? null;
        if (!is_array($children)) {
            return;
        }
        while ($remaining > 0) {
            $paragraph = $children[0] ?? null;
            $inlines = is_array($paragraph) ? ($paragraph['children'] ?? null) : null;
            $first = is_array($inlines) ? ($inlines[0] ?? null) : null;
            if (
                !is_array($paragraph) || $paragraph['type'] !== 'paragraph'
                || !is_array($inlines) || !is_array($first) || ($first['type'] ?? null) !== 'strong'
            ) {
                return;
            }
            $next = $inlines[1] ?? null;
            if ($next === null) {
                array_shift($children);
            } elseif (is_array($next) && in_array($next['type'] ?? null, ['soft_break', 'hard_break'], true)) {
                array_splice($inlines, 0, 2);
                $paragraph['children'] = $inlines;
                $children[0] = $paragraph;
            } else {
                return;
            }
            $node['children'] = $children;
            $remaining--;
        }
    }

    private static function withoutPositions(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        unset($value['pos']);
        foreach ($value as &$child) {
            $child = self::withoutPositions($child);
        }
        unset($child);

        return $value;
    }
}
