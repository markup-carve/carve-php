<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Resolve;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Inline\InlineContext;
use MarkupCarve\Carve\Inline\InlineRunner;
use MarkupCarve\Carve\Node;
use Normalizer;
use function is_string;
use function strlen;

/**
 * Resolution methods for the mutable tree.
 *
 * @internal
 */
trait MutableReferences
{
    /**
     * Link, image and cross-reference destinations, abbreviation expansions, table results.
     *
     * @return void
     */
    private function references(): void
    {
        foreach ($this->keyed as $i) {
            $node = $this->nodes[$i];
            $kind = $node->kind;
            if ($kind === NodeType::Table) {
                $this->table($node);

                continue;
            }
            $key = $node->f['key'] ?? null;
            if (!is_string($key)) {
                continue;
            }
            switch ($kind) {
                case NodeType::Link:
                case NodeType::Image:
                    if (($node->f['namespace'] ?? null) === 'link') {
                        $this->linkReference($node, $key);
                    }

                    break;
                case NodeType::Xref:
                    $this->xref($node, $key);

                    break;
                case NodeType::Abbreviation:
                    unset($node->f['expansion']);
                    $definition = $this->definition($node, $key, 'abbr');
                    if ($definition !== null) {
                        $node->f['expansion'] = $definition->f['expansion'] ?? '';
                    }

                    break;
            }
        }
        $this->snippetReferences();
    }

    /**
     * @return void
     */
    private function snippetReferences(): void
    {
        foreach ($this->snippetReferences as $node) {
            $key = $node->f['key'] ?? null;
            if (is_string($key) && ($node->f['namespace'] ?? null) === 'link') {
                $this->linkReference($node, $key);
            }
        }
    }

    private function xref(Node $node, string $key): void
    {
        $href = $this->referenceTargets->xrefHref($key);
        if ($href !== null) {
            $node->f['href'] = $href;
        } elseif ($this->o->fragmentTargets === null) {
            // A diff fragment lacks the target its view resolved the reference to, and keeps the view's destination.
            unset($node->f['href']);
        }
    }

    /**
     * C2-I-081 to C2-I-084: link definitions first, then the headings for a link.
     *
     * @param \MarkupCarve\Carve\Node $node
     * @param string $key
     *
     * @return void
     */
    private function linkReference(Node $node, string $key): void
    {
        $field = $node->kind === NodeType::Image ? 'src' : 'href';
        $viewHref = $this->o->fragmentTargets === null ? null : $node->f[$field] ?? null;
        // C2-A-115, C2-A-135: the tooltip of a reference use is a result field, copied from its definition.
        unset($node->f[$field], $node->f['tooltip']);
        $definition = $this->definition($node, $key, 'link');
        $node->linkDefinition = $definition;
        if ($definition !== null) {
            $node->f[$field] = $definition->f['href'] ?? '';
            if (isset($definition->f['tooltip'])) {
                $node->f['tooltip'] = $definition->f['tooltip'];
            }

            return;
        }
        // A diff fragment lacks the heading its view resolved the reference to.
        $href = $this->headingHref($node, $key) ?? $viewHref;
        if ($href !== null) {
            $node->f[$field] = $href;
        }
    }

    private function headingHref(Node $node, string $key): ?string
    {
        // The key is read only to meet a heading id; without headings a long key costs its parse for nothing.
        if ($node->kind === NodeType::Image || ($node->f['refForm'] ?? null) === 'shortcut' || !$this->referenceTargets->hasHeadings()) {
            return null;
        }

        return $this->headingForKey($key);
    }

    public function headingForKey(string $key): ?string
    {
        $plain = $this->referenceTargets->cachedPlain($key);
        if ($plain === null) {
            $plain = $this->referenceTargets->rememberPlain($key, PlainText::of(
                InlineRunner::parse($key, [0, strlen($key)], new InlineContext()),
                quotes: $this->o->textQuotes(),
            ));
        }

        return $this->referenceTargets->headingHref($plain);
    }

    private function definition(Node $node, string $key, string $kind): ?Node
    {
        $map = match ($kind) {
            'link' => $this->includeLinkDefs,
            'abbr' => $this->includeAbbrDefs,
            default => $this->includeFootnoteDefs,
        };
        $scope = $this->nodeScope[spl_object_id($node)] ?? 0;
        while ($scope !== 0) {
            if (isset($map[$scope][$key])) {
                return $map[$scope][$key];
            }
            $scope = $this->scopeParent[$scope] ?? 0;
        }

        return match ($kind) {
            'link' => $this->linkDefs[$key] ?? null,
            'abbr' => $this->abbrDefs[$key] ?? null,
            default => $this->footnoteDefs[$key] ?? null,
        };
    }

    /**
     * C2-I-079: runs of spaces, tabs and line breaks become one space; the ends are trimmed.
     *
     * @param string $text
     *
     * @return string
     */
    public static function fold(string $text): string
    {
        // C2-I-079: one character class run, linear; labels are short.
        return trim((string)preg_replace('/[ \t\r\n]+/', ' ', $text), ' ');
    }

    public static function nfc(string $text): string
    {
        // ASCII is NFC already; the check is far cheaper than a normalizer call (as in `Slug::of()`).
        if (preg_match('/[\x80-\xff]/', $text) !== 1) {
            return $text;
        }
        $normalized = Normalizer::normalize($text, Normalizer::FORM_C);

        return is_string($normalized) ? $normalized : $text;
    }
}
