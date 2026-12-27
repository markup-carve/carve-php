<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use DOMDocument;
use DOMElement;
use DOMXPath;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\Import\FragmentEncoding;

/**
 * Checks and rewrites the links of one converted file of a directory import against the converted tree.
 *
 * @internal
 */
final class DirectoryLinks
{
    /**
     * The links found, in tree order.
     *
     * @var list<array<string, string>>
     */
    public array $links = [];

    /**
     * The respelled fragments, in tree order.
     *
     * @var list<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public array $diagnostics = [];

    /**
     * Whether a destination of the tree was rewritten.
     */
    public bool $changed = false;

    /**
     * @param string $source The path of the file in the source tree.
     * @param array<string, true> $outputs The paths of the converted tree.
     * @param array<string, array<string, true>> $ids The heading ids of each converted file.
     * @param array<string, array<string, string|null>> $aliases The folded fragments of each converted file.
     */
    public function __construct(
        private readonly string $source,
        private readonly array $outputs,
        private readonly array $ids,
        private readonly array $aliases,
    ) {
    }

    /**
     * @param array<mixed> $node A node of the encoded tree, rewritten in place.
     * @param string $path The path of the node in the tree.
     */
    public function rewrite(array &$node, string $path = ''): void
    {
        $this->checkRawNode($node);
        $type = $node['type'] ?? null;
        $key = match ($type) {
            NodeType::Link->value, NodeType::LinkReferenceDefinition->value => 'href',
            NodeType::Image->value => 'src',
            default => null,
        };
        if ($key !== null && is_string($node[$key] ?? null) && $node[$key] !== '') {
            // A reference use follows its definition's destination, which the definition reports.
            $use = $type !== NodeType::LinkReferenceDefinition->value && is_string($node['key'] ?? null);
            $replacement = $this->checkDestination($node[$key], !$use);
            if ($replacement !== null && $replacement !== $node[$key]) {
                if (!$use) {
                    $this->reportFragment($node[$key], $replacement, $path);
                }
                $node[$key] = $replacement;
                $this->changed = true;
            }
        }
        foreach ($node as $name => &$value) {
            if (!is_array($value)) {
                continue;
            }
            if (array_is_list($value)) {
                foreach ($value as $index => &$child) {
                    if (is_array($child)) {
                        $this->rewrite($child, $path . '/' . $name . '/' . $index);
                    }
                }
                unset($child);
            } else {
                $this->rewrite($value, $path . '/' . $name);
            }
        }
        unset($value);
    }

    private function reportFragment(string $href, string $replacement, string $path): void
    {
        $from = strstr($href, '#');
        $to = strstr($replacement, '#');
        if ($from === false || $from === $to) {
            return;
        }
        // The Markdown library escapes non-ASCII characters.
        $authored = preg_replace_callback('/(?:%[89A-Fa-f][0-9A-Fa-f])+/', $this->unescaped(...), $from);
        $this->diagnostics[] = new Diagnostic(
            new RecordCode('link-fragment-case-rewritten'),
            Severity::Hint,
            Channel::Parse,
            'Rewrote link fragment ' . $authored . ' to ' . $to . ', the one heading id it matches without regard to case.',
            $path,
        );
    }

    /**
     * @param array<string> $run Percent escapes, which stay where they are no UTF-8.
     */
    private function unescaped(array $run): string
    {
        return $this->isEncoded($run[0]) ? rawurldecode($run[0]) : $run[0];
    }

    /**
     * @param array<mixed> $node
     */
    private function checkRawNode(array $node): void
    {
        $type = $node['type'] ?? null;
        if (
            ($type !== NodeType::RawInline->value && $type !== NodeType::RawBlock->value)
            || ($node['format'] ?? null) !== 'html' || !is_string($node['value'] ?? null)
        ) {
            return;
        }
        foreach (self::rawUrls($node['value']) as $url) {
            $href = $url['target'];
            if ($url['manual']) {
                $this->links[] = ['target' => $href, 'status' => 'unresolved', 'reason' => 'raw HTML srcset needs manual review'];

                continue;
            }
            $replacement = $this->checkDestination($href, true);
            if ($replacement !== null && $replacement !== $href) {
                array_pop($this->links);
                $this->links[] = [
                    'target' => $href,
                    'status' => 'unresolved',
                    'reason' => 'raw HTML link needs manual rewrite',
                ];
            }
        }
    }

    /**
     * The rewritten destination, or null when it stays as it is.
     *
     * @param string $href
     * @param bool $reported Whether the destination's outcome is recorded in `$links`.
     */
    private function checkDestination(string $href, bool $reported): ?string
    {
        if (preg_match('~^[a-z][a-z0-9+.-]*:|^//~i', $href) === 1) {
            return null;
        }
        if (str_starts_with($href, '/')) {
            return $this->unresolved($href, 'site-root path needs route mapping', $reported);
        }
        $parts = parse_url($href);
        if ($parts === false) {
            return $this->unresolved($href, 'invalid URL', $reported);
        }
        $rawPath = $parts['path'] ?? '';
        $fragment = rawurldecode($parts['fragment'] ?? '');
        if (!$this->isEncoded($rawPath) || !$this->isEncoded($parts['fragment'] ?? '')) {
            return $this->unresolved($href, 'invalid URL encoding', $reported);
        }
        $target = $this->target($rawPath);
        if (is_string($target)) {
            return $this->unresolved($href, $target, $reported);
        }
        [$normalized, $mapped] = $target;
        $resolved = $this->resolveFragment($fragment, $mapped);
        if ($resolved === null) {
            return $this->unresolved($href, 'fragment missing from target', $reported);
        }
        $newPath = preg_replace('/\.(md|markdown)$/i', '.crv', $rawPath);
        if ($newPath === null) {
            return $this->unresolved($href, 'invalid URL', $reported);
        }
        if ($rawPath !== '' && $mapped !== $normalized && $newPath === $rawPath) {
            return $this->unresolved($href, 'encoded extension needs manual rewrite', $reported);
        }
        $newHref = self::rewrittenHref($newPath, $parts, $fragment, $resolved);
        if ($reported) {
            $this->links[] = ['target' => $href, 'status' => $newHref === $href ? 'valid' : 'rewritten'];
        }

        return $newHref;
    }

    /**
     * The file a path names in the source tree and in the converted tree, or the reason it names none.
     *
     * @return array{string, string}|string
     */
    private function target(string $rawPath): array|string
    {
        $source = $this->source;
        $relative = $rawPath === '' ? $source : (dirname($source) === '.' ? $rawPath : dirname($source) . '/' . $rawPath);
        $normalized = self::normalizePath(rawurldecode($relative));
        if ($normalized === null) {
            return 'outside source directory';
        }
        $mapped = preg_replace('/\.(md|markdown)$/i', '.crv', $normalized);

        return $mapped === null || !isset($this->outputs[$mapped]) ? 'target missing from output' : [$normalized, $mapped];
    }

    /**
     * Whether every percent sign starts an escape and the escapes give UTF-8.
     */
    private function isEncoded(string $part): bool
    {
        return preg_match('/%(?![0-9A-Fa-f]{2})/', $part) !== 1 && preg_match('//u', rawurldecode($part)) === 1;
    }

    private function unresolved(string $href, string $reason, bool $reported): null
    {
        if ($reported) {
            $this->links[] = ['target' => $href, 'status' => 'unresolved', 'reason' => $reason];
        }

        return null;
    }

    private function resolveFragment(string $fragment, string $mapped): ?string
    {
        if ($fragment === '' || isset($this->ids[$mapped][$fragment])) {
            return $fragment;
        }
        $key = function_exists('mb_strtolower') ? mb_strtolower($fragment, 'UTF-8') : strtolower($fragment);

        return $this->aliases[$mapped][$key] ?? null;
    }

    /**
     * @param string $path
     * @param array<string, mixed> $parts
     * @param string $fragment
     * @param string $resolved
     */
    private static function rewrittenHref(string $path, array $parts, string $fragment, string $resolved): string
    {
        $rawQuery = $parts['query'] ?? null;
        $rawFragment = $parts['fragment'] ?? null;
        $query = is_string($rawQuery) ? '?' . $rawQuery : '';
        $hash = is_string($rawFragment)
            ? '#' . ($resolved === $fragment ? $rawFragment : (new FragmentEncoding())->of($resolved))
            : '';

        return $path . $query . $hash;
    }

    /**
     * @return list<array{target: string, manual: bool}>
     */
    private static function rawUrls(string $html): array
    {
        $document = new DOMDocument();
        $before = libxml_use_internal_errors(true);
        try {
            $document->loadHTML('<?xml encoding="UTF-8"><body>' . $html, LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($before);
        }
        $out = [];
        $query = '//*[@href or @src or @poster or @action or @formaction or @data or @srcset or @imagesrcset]';
        $query .= '[not(ancestor::template)]';
        $nodes = (new DOMXPath($document))->query($query);
        foreach ($nodes ?: [] as $element) {
            if (!$element instanceof DOMElement) {
                continue;
            }
            foreach (['href', 'src', 'poster', 'data', 'action', 'formaction', 'srcset', 'imagesrcset'] as $name) {
                if (!self::rawAttributeApplies($element, $name)) {
                    continue;
                }
                $value = $element->getAttribute($name);
                if ($name === 'srcset' || $name === 'imagesrcset') {
                    if (stripos($value, 'data:') !== false) {
                        $out[] = ['target' => $value, 'manual' => true];
                    } else {
                        foreach (self::srcsetUrls($value) as $url) {
                            $out[] = ['target' => $url, 'manual' => false];
                        }
                    }
                } else {
                    $out[] = ['target' => self::normalizeUrl($value), 'manual' => false];
                }
            }
        }

        return $out;
    }

    private static function rawAttributeApplies(DOMElement $element, string $name): bool
    {
        if (!$element->hasAttribute($name)) {
            return false;
        }

        return match ($name) {
            'data' => $element->localName === 'object',
            'action' => $element->localName === 'form',
            'formaction' => in_array($element->localName, ['button', 'input'], true),
            default => true,
        };
    }

    private static function normalizeUrl(string $value): string
    {
        return str_replace(["\t", "\n", "\r"], '', trim($value, "\x00..\x20"));
    }

    /**
     * @return list<string>
     */
    private static function srcsetUrls(string $value): array
    {
        $out = [];
        $at = 0;
        $length = strlen($value);
        while ($at < $length) {
            while ($at < $length && (ctype_space($value[$at]) || $value[$at] === ',')) {
                $at++;
            }
            $start = $at;
            while ($at < $length && !ctype_space($value[$at])) {
                $at++;
            }
            $url = rtrim(substr($value, $start, $at - $start), ',');
            if ($url !== '') {
                $out[] = self::normalizeUrl($url);
            }
            while ($at < $length && $value[$at] !== ',') {
                $at++;
            }
            $at++;
        }

        return $out;
    }

    private static function normalizePath(string $path): ?string
    {
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '..') {
                if ($parts === []) {
                    return null;
                }
                array_pop($parts);
            } elseif ($part !== '' && $part !== '.') {
                $parts[] = $part;
            }
        }

        return implode('/', $parts);
    }
}
