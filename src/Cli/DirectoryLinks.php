<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use DOMDocument;
use DOMElement;
use DOMXPath;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Import\AuthoredFragments;
use MarkupCarve\Carve\Import\HeadingFragmentRewrite;
use MarkupCarve\Carve\Import\RewrittenFragment;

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
     * The fragments rewritten to the id of a heading, which the import of the file could not see.
     *
     * @var list<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public array $fragments = [];

    /**
     * Whether a destination of the tree was rewritten.
     */
    public bool $changed = false;

    /**
     * @param string $source The path of the file in the source tree.
     * @param array<string, true> $outputs The paths of the converted tree.
     * @param \MarkupCarve\Carve\Cli\DirectoryTargets $targets
     * @param \MarkupCarve\Carve\Import\AuthoredFragments $authored The links that the import of the file rewrote already.
     */
    public function __construct(
        private readonly string $source,
        private readonly array $outputs,
        private readonly DirectoryTargets $targets,
        private readonly AuthoredFragments $authored = new AuthoredFragments(),
    ) {
    }

    /**
     * @param array<mixed> $node A node of the encoded tree, rewritten in place.
     * @param string $path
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
        if ($key !== null && isset($node[$key]) && is_string($node[$key])) {
            // A reference use follows its definition's destination, which the definition reports.
            $use = $type !== NodeType::LinkReferenceDefinition->value && is_string($node['key'] ?? null);
            $replacement = $this->checkDestination($node[$key], !$use, str_starts_with($node[$key], '#'), $path);
            if ($replacement !== null && $replacement !== $node[$key]) {
                $node[$key] = $replacement;
                $this->changed = true;
            }
        }
        foreach ($node as $field => &$value) {
            if (!is_array($value)) {
                continue;
            }
            if (array_is_list($value)) {
                foreach ($value as $index => &$child) {
                    if (is_array($child)) {
                        $this->rewrite($child, $path . '/' . $field . '/' . $index);
                    }
                }
                unset($child);
            } else {
                $this->rewrite($value, $path . '/' . $field);
            }
        }
        unset($value);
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
            $replacement = $this->checkDestination($href, true, false);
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
     * @param bool $translated Whether the import of the file already gave the fragment its Carve id.
     * @param string|null $path The node whose destination takes the rewritten fragment.
     */
    private function checkDestination(string $href, bool $reported, bool $translated, ?string $path = null): ?string
    {
        if ($href === '' || preg_match('~^[a-z][a-z0-9+.-]*:|^//~i', $href) === 1) {
            return null;
        }
        $parts = parse_url($href);
        $refused = $this->refusal($href);
        if ($refused !== null || $parts === false) {
            return $this->unresolved($href, $refused ?? 'invalid URL', $reported);
        }
        $rawPath = $parts['path'] ?? '';
        $source = $this->source;
        $relative = $rawPath === '' ? $source : (dirname($source) === '.' ? $rawPath : dirname($source) . '/' . $rawPath);
        $normalized = self::normalizePath(rawurldecode($relative));
        if ($normalized === null) {
            return $this->unresolved($href, 'outside source directory', $reported);
        }
        $mapped = preg_replace('/\.(md|markdown)$/i', '.crv', $normalized);
        if ($mapped === null || !isset($this->outputs[$mapped])) {
            return $this->unresolved($href, 'target missing from output', $reported);
        }
        $fragment = rawurldecode($parts['fragment'] ?? '');
        $resolved = $this->resolveFragment($fragment, $mapped, $translated);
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
        $newHref = $this->rewrittenHref($newPath, $parts, $fragment, $resolved);
        if ($reported) {
            $this->noteLink($this->authored->of($path, $href), $newHref);
            $this->noteFragment($fragment, $resolved, $mapped, $path);
        }

        return $newHref;
    }

    private function noteLink(string $target, string $destination): void
    {
        $this->links[] = ['target' => $target, 'status' => $destination === $target ? 'valid' : 'rewritten'];
    }

    private function noteFragment(string $fragment, string $resolved, string $mapped, ?string $path): void
    {
        if ($path !== null && $resolved !== $fragment) {
            $isAlias = $resolved === $this->targets->of($mapped)?->alias($fragment);
            $this->fragments[] = (new RewrittenFragment())->diagnostic($fragment, $resolved, $isAlias, $path);
        }
    }

    /**
     * Why a destination names no file, before the files are asked.
     */
    private function refusal(string $href): ?string
    {
        if (str_starts_with($href, '/')) {
            return 'site-root path needs route mapping';
        }
        $isEncoded = preg_match('/%(?![0-9a-f]{2})/i', $href) !== 1 && preg_match('//u', rawurldecode($href)) === 1;

        return $isEncoded ? null : 'invalid URL encoding';
    }

    private function unresolved(string $href, string $reason, bool $reported): null
    {
        if ($reported) {
            $this->links[] = ['target' => $href, 'status' => 'unresolved', 'reason' => $reason];
        }

        return null;
    }

    private function resolveFragment(string $fragment, string $mapped, bool $translated): ?string
    {
        if ($fragment === '') {
            return $fragment;
        }
        $targets = $this->targets->of($mapped);

        return $translated ? $targets?->resolveId($fragment) : $targets?->resolve($fragment);
    }

    /**
     * @param string $path
     * @param array<string, mixed> $parts
     * @param string $fragment
     * @param string $resolved
     */
    private function rewrittenHref(string $path, array $parts, string $fragment, string $resolved): string
    {
        $rawQuery = $parts['query'] ?? null;
        $rawFragment = $parts['fragment'] ?? null;
        $query = is_string($rawQuery) ? '?' . $rawQuery : '';
        $hash = is_string($rawFragment) ? '#' . ($resolved === $fragment ? $rawFragment : HeadingFragmentRewrite::encoded($resolved)) : '';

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
