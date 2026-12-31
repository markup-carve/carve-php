<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\Output;

use Closure;
use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Html\AttrValuePolicy;
use MarkupCarve\Carve\Html\AttrWriter;
use MarkupCarve\Carve\Html\BlankedDestinations;
use MarkupCarve\Carve\Html\Escape;
use MarkupCarve\Carve\Html\IdPrefix;
use MarkupCarve\Carve\Html\RenderLog;
use MarkupCarve\Carve\Html\UrlPolicy;

/**
 * C2-X-084, C2-X-085: checks the whole output of an extension renderer, then writes it with the escaping, filters and
 * `idPrefix` mapping of the core. Both render paths build one with their own way to render a `Content` node.
 *
 * @internal
 */
final class OutputWriter
{
    /**
     * C2-X-084: output nested deeper than this fails the check.
     *
     * @var int
     */
    public const MAX_DEPTH = 256;

    /**
     * @var array<string, true>
     */
    private const VOID = [
        'area' => true,
        'base' => true,
        'br' => true,
        'col' => true,
        'embed' => true,
        'hr' => true,
        'img' => true,
        'input' => true,
        'link' => true,
        'meta' => true,
        'source' => true,
        'track' => true,
        'wbr' => true,
    ];

    /**
     * C2-X-084: elements whose content or effect the host cannot check.
     *
     * @var array<string, true>
     */
    private const REFUSED = [
        'animate' => true,
        'applet' => true,
        'base' => true,
        'embed' => true,
        'frame' => true,
        'frameset' => true,
        'iframe' => true,
        'link' => true,
        'meta' => true,
        'noembed' => true,
        'noframes' => true,
        'noscript' => true,
        'object' => true,
        'plaintext' => true,
        'script' => true,
        'set' => true,
        'style' => true,
        'template' => true,
        'title' => true,
        'xmp' => true,
    ];

    /**
     * C2-X-085: the URL sinks besides `url_list_attributes`.
     *
     * @var array<string, true>
     */
    public const URL_SINKS = [
        'href' => true,
        'xlink:href' => true,
        'src' => true,
        'action' => true,
        'poster' => true,
        'cite' => true,
    ];

    private readonly AttrValuePolicy $policy;

    private ?Node $at = null;

    /**
     * @param \MarkupCarve\Carve\EngineOptions $o
     * @param \MarkupCarve\Carve\Html\RenderLog $log
     * @param \Closure(\MarkupCarve\Carve\Extension\Output\Content): string $content The core HTML of a content node.
     * @param \MarkupCarve\Carve\Html\BlankedDestinations $blanked
     * @param bool $oldOnly C2-H-222: an old-only region of a diff omits ids and names and escapes raw HTML.
     */
    public function __construct(
        private readonly Options $o,
        private readonly RenderLog $log,
        private readonly Closure $content,
        private readonly BlankedDestinations $blanked,
        private readonly bool $oldOnly = false,
    ) {
        $this->policy = new AttrValuePolicy();
    }

    /**
     * The HTML of checked output.
     *
     * @param \MarkupCarve\Carve\Extension\Output\OutputNode $node
     * @param bool $trustedRaw C2-X-086: the renderer may return `raw` nodes.
     * @param bool $svgImage C2-X-059: the `src` of an `img` may hold the `data:` URL of the `imgFence` image.
     * @param \MarkupCarve\Carve\Ast\Node|null $at The extension node, which a loss of the output names.
     * @param string $pad The indent of a block output; the core writes it itself when the output starts with blocks.
     *
     * @return string
     */
    public function write(OutputNode $node, bool $trustedRaw = false, bool $svgImage = false, ?Node $at = null, string $pad = ''): string
    {
        $this->check($node, $trustedRaw, 1);
        $outer = $this->at;
        $this->at = $at;
        try {
            return ($pad === '' || self::startsWithBlocks($node) ? '' : $pad) . $this->html($node, $svgImage);
        } finally {
            $this->at = $outer;
        }
    }

    /**
     * Whether the first thing the output writes is a block child list, whose first line the core indents.
     */
    private static function startsWithBlocks(OutputNode $node): bool
    {
        while ($node instanceof Fragment && $node->children !== []) {
            $node = $node->children[0];
        }

        return $node instanceof Content && $node->block && $node->nodes !== [];
    }

    /**
     * @throws \MarkupCarve\Carve\Extension\Output\InvalidOutput
     */
    private function check(OutputNode $node, bool $trustedRaw, int $depth): void
    {
        if ($depth > self::MAX_DEPTH) {
            throw new InvalidOutput('output nested deeper than ' . self::MAX_DEPTH);
        }
        if ($node instanceof Element) {
            $this->checkElement($node, $trustedRaw, $depth);
        } elseif ($node instanceof Fragment) {
            $this->checkChildren($node->children, $trustedRaw, $depth);
        } elseif ($node instanceof Content) {
            foreach ($node->nodes as $child) {
                if ($node->block ? !$child instanceof BlockContent : !$child instanceof InlineContent) {
                    throw new InvalidOutput('a content node holds a node of the wrong role');
                }
            }
        } elseif ($node instanceof Raw) {
            if (!$trustedRaw) {
                throw new InvalidOutput('a raw node from a renderer without trustedRaw');
            }
        } elseif (!$node instanceof Text) {
            throw new InvalidOutput('not an output node');
        }
    }

    /**
     * @throws \MarkupCarve\Carve\Extension\Output\InvalidOutput
     */
    private function checkElement(Element $element, bool $trustedRaw, int $depth): void
    {
        $name = strtolower($element->name);
        if (preg_match('/^[A-Za-z][A-Za-z0-9-]*$/D', $element->name) !== 1 || isset(self::REFUSED[$name])) {
            throw new InvalidOutput('the element name ' . $element->name . ' is refused');
        }
        if (isset(self::VOID[$name]) && $element->children !== []) {
            throw new InvalidOutput('the void element ' . $name . ' has children');
        }
        $seen = [];
        foreach ($element->attributes as $attribute) {
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_.:-]*$/D', $attribute->name) !== 1) {
                throw new InvalidOutput('an invalid attribute on ' . $name);
            }
            $key = strtolower($attribute->name);
            if (isset($seen[$key])) {
                throw new InvalidOutput('the attribute ' . $key . ' is written twice');
            }
            $seen[$key] = true;
        }
        $this->checkChildren($element->children, $trustedRaw, $depth);
    }

    /**
     * @param array<object|scalar|null> $children Typed as output nodes; a host may still pass anything.
     * @param bool $trustedRaw
     * @param int $depth
     *
     * @throws \MarkupCarve\Carve\Extension\Output\InvalidOutput
     */
    private function checkChildren(array $children, bool $trustedRaw, int $depth): void
    {
        foreach ($children as $child) {
            if (!$child instanceof OutputNode) {
                throw new InvalidOutput('not an output node');
            }
            $this->check($child, $trustedRaw, $depth + 1);
        }
    }

    private function html(OutputNode $node, bool $svgImage): string
    {
        if ($node instanceof Text) {
            return Escape::text($node->value);
        }
        if ($node instanceof Element) {
            return $this->element($node, $svgImage);
        }
        if ($node instanceof Fragment) {
            $out = '';
            foreach ($node->children as $child) {
                $out .= $this->html($child, $svgImage);
            }

            return $out;
        }
        if ($node instanceof Content) {
            return ($this->content)($node);
        }

        // C2-H-222: old-only raw HTML is written as text.
        return $node instanceof Raw ? ($this->oldOnly ? Escape::text($node->html) : $node->html) : '';
    }

    private function element(Element $element, bool $svgImage): string
    {
        $name = $element->name;
        $out = '<' . $name;
        foreach ($element->attributes as $attribute) {
            $out .= $this->attribute($attribute, strtolower($name), $svgImage);
        }
        if (isset(self::VOID[strtolower($name)])) {
            // `PhpRender(xhtml: true)` writes every element of the render as XML, the extension's too.
            return $out . ($this->o->xhtml ? ' />' : '>');
        }
        $out .= '>';
        foreach ($element->children as $child) {
            $out .= $this->html($child, $svgImage);
        }

        return $out . '</' . $name . '>';
    }

    private function attribute(Attribute $attribute, string $element, bool $svgImage): string
    {
        $lower = strtolower($attribute->name);
        if ($this->policy->blockedName($lower)) {
            return '';
        }
        if ($this->oldOnly && ($lower === 'id' || $lower === 'name')) {
            return '';
        }
        $value = $attribute->value;
        if ($value === true) {
            return ' ' . $attribute->name . ($this->o->xhtml ? '=""' : '');
        }
        if ($value === '' && $this->blanked->has($attribute)) {
            $this->log->loss('destination-denied', 'error', at: $this->at);
        } elseif (isset(self::URL_SINKS[$lower]) || isset(Tables::URL_LIST_ATTRIBUTES[$lower])) {
            $value = $this->destination($lower, $value, $svgImage && $element === 'img' && $lower === 'src');
        } elseif ($lower === 'style' && AttrWriter::styleFails($value)) {
            $value = '';
        }

        // C2-X-085: a `name` takes the mapping on every element, as an id does.
        $mapped = $lower === 'name' ? ($this->o->idPrefix === '' ? $value : $this->o->idPrefix . $value)
            : IdPrefix::map($this->o->idPrefix, $lower, $value, $element);

        return ' ' . $attribute->name . '="' . Escape::attr($mapped) . '"';
    }

    /**
     * C2-H-159, C2-H-160: a failed destination is written empty and reported.
     */
    private function destination(string $lower, string $value, bool $svgImage): string
    {
        if ($svgImage && str_starts_with($value, 'data:image/svg+xml')) {
            return $value;
        }
        $list = Tables::URL_LIST_ATTRIBUTES[$lower] ?? null;
        $tokens = $list === null ? [$value] : preg_split($list ? '/[\s,]+/' : '/\s+/', $value, -1, PREG_SPLIT_NO_EMPTY);
        foreach ($tokens ?: [] as $token) {
            if (!UrlPolicy::passes($token, $this->o)) {
                $this->log->loss('destination-denied', 'error', at: $this->at);

                return '';
            }
        }

        return $value;
    }
}
