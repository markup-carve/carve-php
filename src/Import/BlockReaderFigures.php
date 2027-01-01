<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * A cohesive part of the HTML block reader.
 *
 * @internal
 */
trait BlockReaderFigures
{
    /**
     * C2-M-030: `<pre>` is a code block; `language-` gives the syntax; `data-carve-label` the label (C2-H-186).
     *
     * @return array<string, mixed>
     */
    private function pre(HtmlNode $node): array
    {
        $codes = array_values(array_filter($node->children, static fn (HtmlNode $n): bool => $n->isElement('code')));
        $code = $codes[0] ?? null;
        $language = $this->codeLanguage($codes);
        $value = $this->codeText($node, $codes !== []);
        $out = ['type' => 'code_block', 'value' => $value !== '' && !str_ends_with($value, "\n") ? $value . "\n" : $value];
        if ($language !== null && $language !== '') {
            $out['syntax'] = $language;
        }
        $title = $node->attr('title');
        if ($title !== null) {
            $out['title'] = [['type' => 'text', 'value' => Attrs::oneLine($node, 'title', $title, $this->context)]];
        }
        $label = $this->codeLabel($node, $code);
        if ($label !== null) {
            $out['groupLabel'] = $label;
        }

        return $out + Attrs::of($node, $this->context, $title === null ? [] : ['title']);
    }

    /**
     * C2-M-030: the first `<code>` with a `language-` class names the language; every other attribute is reported.
     *
     * @param array<int, \MarkupCarve\Carve\Import\HtmlNode> $codes
     */
    private function codeLanguage(array $codes): ?string
    {
        $language = null;
        foreach ($codes as $code) {
            $classes = $code->classes();
            $own = null;
            foreach ($classes as $class) {
                if (str_starts_with($class, 'language-')) {
                    $own = substr($class, 9);

                    break;
                }
            }
            $language ??= $own;
            $named = $own !== null && $own === $language ? 1 : 0;
            if (count($classes) > $named || array_diff(array_keys($code->attrs), ['class']) !== []) {
                $this->context->report($code, 'import-attribute-dropped', 'Code element attributes other than language dropped');
            }
        }

        return $language;
    }

    /**
     * C2-M-030: the text of the `<code>` children with the whitespace between them; other text beside them is reported.
     */
    private function codeText(HtmlNode $node, bool $hasCode): string
    {
        $value = '';
        $between = '';
        $seen = false;
        $lost = false;
        foreach ($node->children as $child) {
            $text = Elements::codeValue($child, $this->context, "\n");
            if (!$hasCode) {
                $value .= $text;
            } elseif ($child->isElement('code')) {
                $value .= $between . $text;
                $between = '';
                $seen = true;
            } else {
                $space = (string)preg_replace('/[^ \t\n\f\r]+/', '', $text);
                $lost = $lost || $space !== $text;
                $between .= $seen ? $space : '';
            }
        }
        if ($lost) {
            $this->context->report($node, 'import-structure-repaired', 'Text beside the code of a pre element dropped');
        }

        return $value;
    }

    private function codeLabel(HtmlNode $node, ?HtmlNode $code): ?string
    {
        $label = $node->attr('data-carve-label');
        if ($label === null) {
            return null;
        }
        $only = $code !== null && array_filter($node->children, static fn (HtmlNode $n): bool => $n !== $code) === [];
        if ($only && strpbrk($label, "]\n\r") === false) {
            return $label;
        }
        $reason = $only ? 'the value is no fence label' : 'the element holds more than its code';
        $this->context->ignoredCarrier($node, 'data-carve-label', $reason);

        return null;
    }

    /**
     * C2-M-042, C2-M-043, C2-H-199: a figure, a figure group and its panels.
     *
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     * @param array<string> $drop
     *
     * @return array<string, mixed>
     */
    public function figure(HtmlNode $node, array $drop = []): array
    {
        $group = ($node->classes()[0] ?? null) === 'carve-figure-group';
        $caption = $node->firstElement('figcaption');
        $nodes = array_values(array_filter($node->children, static fn (HtmlNode $n): bool => $n !== $caption));
        if ($group) {
            $children = [];
            foreach ($nodes as $child) {
                array_push($children, ...($child->isElement('figure') ? [$this->panel($child)] : $this->block($child)));
            }
        } else {
            $children = $this->flow($nodes, $node);
        }
        $captionPart = $caption === null ? [] : ['caption' => $this->caption($caption)];
        if ($group) {
            return FigureGroups::mark(['type' => 'figure_group', 'children' => $children] + $captionPart
                + Attrs::withoutClasses(Attrs::of($node, $this->context), ['carve-figure-group']), $node, $this->context);
        }
        $own = Attrs::withoutClasses(Attrs::of($node, $this->context), $drop);
        if ($caption !== null) {
            $children = $this->joinCaptionedAlt($children, $node);
        }
        $only = count($children) === 1 ? $children[0] : null;
        if ($only !== null && self::takesCaption($only, $caption !== null)) {
            $collapsed = $this->mergeFigureAttributes($node, array_merge($only, $captionPart), $own);

            return $collapsed['type'] === 'figure_group' ? FigureGroups::mark($collapsed, $node, $this->context) : $collapsed;
        }

        return FigureGroups::mark(['type' => 'figure_group', 'children' => $children] + $captionPart + $own, $node, $this->context);
    }

    /**
     * The image of a paragraph that only its wrapped alt text keeps from being a block image (C2-B-197).
     *
     * @param array<string, mixed> $block
     *
     * @return array<string, mixed>|null
     */
    private static function wrappedImage(array $block): ?array
    {
        $children = $block['type'] === 'paragraph' ? J::nodes($block) : [];
        $only = count($children) === 1 ? $children[0] : null;
        if ($only === null || $only['type'] !== 'image' || ($only['refForm'] ?? null) === 'shortcut') {
            return null;
        }

        return self::altWraps($only) ? $only : null;
    }

    /**
     * C2-M-043: only a block image takes a caption, so the alt text of a captioned image stands on one line.
     *
     * @param array<array<string, mixed>> $children
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     *
     * @return array<array<string, mixed>>
     */
    private function joinCaptionedAlt(array $children, HtmlNode $node): array
    {
        $image = count($children) === 1 ? self::wrappedImage($children[0]) : null;
        if ($image === null) {
            return $children;
        }
        $this->context->report($node, 'import-whitespace-normalized', 'Line break in the alt text of a captioned image read as a space');

        return [array_merge($children[0], ['role' => 'image', 'children' => [Whitespace::joinAltLines($image)]])];
    }

    /**
     * C2-M-043: figure attributes precede the captionable block's attributes; later scalar values win.
     *
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     * @param array<string, mixed> $block
     * @param array<string, mixed> $figure
     *
     * @return array<string, mixed>
     */
    private function mergeFigureAttributes(HtmlNode $node, array $block, array $figure): array
    {
        if (Attrs::hasLanguage($figure) && Attrs::hasLanguage($block)) {
            $this->context->report($node, 'import-attribute-dropped', 'Figure lang replaced by the child');
            unset($figure['lang']);
            $figure = Attrs::withoutKeys($figure, ['lang']);
        }
        $outer = J::attrs($figure);
        $inner = J::attrs($block);
        $attrs = $outer;
        if (J::classes($inner) !== []) {
            $attrs['classes'] = array_merge(J::classes($outer), J::classes($inner));
        }
        if (isset($inner['id'])) {
            if (isset($outer['id'])) {
                $this->context->report($node, 'import-attribute-dropped', 'Figure id replaced by the child id');
            }
            $attrs['id'] = $inner['id'];
        }
        $pairs = J::pairs($outer);
        foreach (J::pairs($inner) as [$key, $value]) {
            $found = false;
            foreach ($pairs as $index => [$oldKey]) {
                if ($oldKey === $key) {
                    $pairs[$index][1] = $value;
                    $this->context->report($node, 'import-attribute-dropped', 'Figure attribute ' . $key . ' replaced by the child');
                    $found = true;

                    break;
                }
            }
            if (!$found) {
                $pairs[] = [$key, $value];
            }
        }
        if ($pairs !== []) {
            $attrs['keyValues'] = $pairs;
        }
        if ($attrs !== []) {
            $block['attrs'] = $attrs;
        }
        foreach (['lang', 'dir'] as $field) {
            if (isset($figure[$field]) && !isset($block[$field])) {
                $block[$field] = $figure[$field];
            } elseif (isset($figure[$field], $block[$field])) {
                $this->context->report($node, 'import-attribute-dropped', 'Figure ' . $field . ' replaced by the child');
            }
        }

        return $block;
    }

    /**
     * C2-M-043, C2-A-082: the blocks with a caption slot, which the figure's caption may fill; a figure group is one.
     *
     * @param array<string, mixed> $block
     * @param bool $captioned
     *
     * @return bool
     */
    private static function takesCaption(array $block, bool $captioned): bool
    {
        if (!$captioned && self::wrappedImage($block) !== null) {
            return true;
        }
        $slot = in_array($block['type'], ['code_block', 'block_quote', 'table', 'figure_group'], true)
            || ($block['type'] === 'paragraph' && isset($block['role']));

        return $slot && (!$captioned || !isset($block['caption']));
    }

    /**
     * @return array<string, mixed>
     */
    private function panel(HtmlNode $node): array
    {
        $inner = $node->elements();
        $panel = ($node->classes()[0] ?? null) === 'carve-figure-panel';
        if ($panel && count($inner) === 1 && $inner[0]->name === 'table' && count($node->attrs) === 1) {
            return $this->tables()->table($inner[0]);
        }

        return $this->figure($node, $panel ? ['carve-figure-panel'] : []);
    }

    /**
     * @return array<string, mixed>
     */
    public function caption(HtmlNode $node): array
    {
        $children = $this->blocks($node);
        foreach ($children as $child) {
            if ($child['type'] === 'paragraph' && !isset($child['caption']) && isset($child['role'])) {
                $this->context->captionRole = true;
            }
        }

        return ['type' => 'caption', 'children' => $children] + Attrs::of($node, $this->context);
    }

    /**
     * @return array<array<string, mixed>>
     */
    private function fallback(HtmlNode $node): array
    {
        if ($node->name === 'img') {
            $image = $this->inline->carriers->links->image($node);
            if (self::isBlockImage($image)) {
                return [['type' => 'paragraph', 'role' => 'image', 'children' => $image]];
            }

            $image = Whitespace::edges(Whitespace::breaks(Whitespace::coalesce($image), $node, $this->context), $node, $this->context);

            return $image === [] ? [] : [self::paragraph($image)];
        }
        $children = Whitespace::edges($this->inline->inline($node), $node, $this->context);

        return $children === [] ? [] : [self::paragraph($children)];
    }
}
