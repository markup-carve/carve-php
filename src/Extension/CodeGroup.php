<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use Closure;
use InvalidArgumentException;
use MarkupCarve\Carve\Ast\Generated\BlockExtension;
use MarkupCarve\Carve\Ast\Generated\CodeBlock;
use MarkupCarve\Carve\Ast\Generated\Comment;
use MarkupCarve\Carve\Ast\Generated\Div;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\NodeSlots;

/**
 * Provisional. `::: code-group` of code blocks as one switcher with a panel per block (`carve.codeGroup`).
 */
final class CodeGroup
{
    /**
     * @param string $wrapperClass
     * @param string $panelClass
     * @param string $labelClass
     * @param string $radioClass
     * @param string $idPrefix
     * @param string|null $groupLabel
     * @param (\Closure(string, string|null): string)|null $highlighter
     */
    private function __construct(
        private readonly string $wrapperClass,
        private readonly string $panelClass,
        private readonly string $labelClass,
        private readonly string $radioClass,
        private readonly string $idPrefix,
        private readonly ?string $groupLabel,
        private readonly ?Closure $highlighter,
    ) {
    }

    /**
     * @param string $mode `css`: radio inputs, no script. `aria`: tab roles, needs a script to switch panels.
     * @param string $wrapperClass
     * @param string $panelClass
     * @param string $labelClass
     * @param string $radioClass
     * @param string $idPrefix Prefix of the generated ids.
     * @param string|null $groupLabel Name of the group; default the `codeGroup` label (C2-H-125).
     * @param (\Closure(string, string|null): string)|null $highlighter Replaces the core code block HTML of a panel.
     *
     * @throws \InvalidArgumentException
     *
     * @return \MarkupCarve\Carve\Extension\Bundle
     */
    public static function bundle(
        string $mode = 'css',
        string $wrapperClass = 'code-group',
        string $panelClass = 'code-group-panel',
        string $labelClass = 'code-group-label',
        string $radioClass = 'code-group-radio',
        string $idPrefix = 'codegroup',
        ?string $groupLabel = null,
        ?Closure $highlighter = null,
    ): Bundle {
        if ($mode !== 'css' && $mode !== 'aria') {
            throw new InvalidArgumentException('codeGroup: unknown mode ' . $mode);
        }
        $group = new self($wrapperClass, $panelClass, $labelClass, $radioClass, $idPrefix, $groupLabel, $highlighter);

        return new Bundle([
            new ExtensionDefinition(
                'carve.codeGroup',
                '1',
                ['panels'],
                matcher: ['form' => 'div', 'name' => 'code-group'],
                transform: new ClosureTransform(self::transform(...)),
                renderer: new ClosureRenderer($mode === 'aria' ? $group->renderAria(...) : $group->renderCss(...)),
                buildTimeRenderer: new ClosureRenderer($group->renderStatic(...)),
            ),
        ]);
    }

    private function renderCss(TypedNode $node, RenderHost $host): string
    {
        $group = ($host->nextId)($this->idPrefix);
        $controls = '';
        $bodies = '';
        foreach (self::panels($node, $host) as $at => $panel) {
            $id = $group . '-tab-' . ($at + 1);
            $writtenId = $host->attribute('id', $id);
            $controls .= '<input type="radio" name="' . $host->attribute('id', $group) . '" id="' . $writtenId . '" class="'
                . self::attr($this->radioClass) . '"' . ($panel['selected'] ? ' checked' : '') . '><label for="' . $writtenId
                . '" class="' . self::attr($this->labelClass) . '">' . RenderHost::escapeText($panel['label']) . '</label>';
            $bodies .= '<div class="' . self::attr($this->panelClass) . '" role="group" aria-label="'
                . self::attr($panel['label']) . '">' . $this->code($panel, $host) . '</div>';
        }

        return $this->wrapper($node, $host, 'group') . $controls . $bodies . '</div>';
    }

    private function renderAria(TypedNode $node, RenderHost $host): string
    {
        $group = ($host->nextId)($this->idPrefix);
        $controls = '';
        $bodies = '';
        foreach (self::panels($node, $host) as $at => $panel) {
            $tab = $group . '-tab-' . ($at + 1);
            $body = $group . '-panel-' . ($at + 1);
            $selected = $panel['selected'];
            $writtenTab = $host->attribute('id', $tab);
            $writtenBody = $host->attribute('id', $body);
            // `type="button"`: a bare button inside a form would submit it.
            $controls .= '<button type="button" role="tab" id="' . $writtenTab . '" aria-selected="' . ($selected ? 'true' : 'false')
                . '" aria-controls="' . $writtenBody . '" class="' . self::attr($this->labelClass) . '"'
                . ($selected ? '' : ' tabindex="-1"') . '>' . RenderHost::escapeText($panel['label']) . '</button>';
            $bodies .= '<div role="tabpanel" id="' . $writtenBody . '" aria-labelledby="' . $writtenTab . '" class="'
                . self::attr($this->panelClass) . '"' . ($selected ? '' : ' hidden') . '>' . $this->code($panel, $host) . '</div>';
        }

        return $this->wrapper($node, $host, 'tablist') . $controls . $bodies . '</div>';
    }

    /**
     * C2-X-052: self-contained; one section per panel headed by its label, no controls and no generated ids.
     */
    private function renderStatic(TypedNode $node, RenderHost $host): string
    {
        $sections = '';
        foreach (self::panels($node, $host) as $panel) {
            $sections .= '<section class="' . self::attr($this->panelClass) . '"><h3 class="' . self::attr($this->labelClass) . '">'
                . RenderHost::escapeText($panel['label']) . '</h3>' . $this->code($panel, $host) . '</section>';
        }

        return $this->wrapper($node, $host, 'group') . $sections . '</div>';
    }

    private function wrapper(TypedNode $node, RenderHost $host, string $role): string
    {
        if (!$node instanceof BlockExtension) {
            return '<div>';
        }
        $attrs = $node->attrs;
        $name = $this->groupLabel ?? $host->label('codeGroup', 'Code examples');
        $pairs = [];
        if (AuthorAttrs::value($attrs, 'role') === null) {
            $pairs[] = ['role', $role];
        }
        if ($name !== '' && AuthorAttrs::value($attrs, 'aria-label') === null && AuthorAttrs::value($attrs, 'aria-labelledby') === null) {
            $pairs[] = ['aria-label', $name];
        }
        $decorated = NodeAttributes::with($attrs, [$this->wrapperClass], $pairs, true);

        return '<div' . $host->attributes($node->withAttrs($decorated)) . '>';
    }

    /**
     * @param array{
     *     block: \MarkupCarve\Carve\Ast\Generated\CodeBlock,
     *     node: \MarkupCarve\Carve\Ast\Generated\CodeBlock|\MarkupCarve\Carve\Ast\Generated\BlockExtension,
     *     label: string,
     *     selected: bool,
     * } $panel
     * @param \MarkupCarve\Carve\Extension\RenderHost $host
     */
    private function code(array $panel, RenderHost $host): string
    {
        if ($this->highlighter === null) {
            return ($host->blocks)([self::withoutSelected($panel['node'])]);
        }
        $block = $panel['block'];
        $html = ($this->highlighter)(rtrim($block->value, "\n"), $block->syntax);
        $caption = $block->caption;
        if ($caption === null) {
            return $html;
        }
        $content = $caption->children;
        $first = $content[0] ?? null;
        $text = count($content) === 1 && $first instanceof Paragraph
            ? ($host->inlines)($first->children) : ($host->blocks)($content);

        return '<figure' . $host->attributes(self::withoutSelected($panel['node'])) . '>' . $html
            . '<figcaption' . $host->attributes($caption, false) . '>' . $text . '</figcaption></figure>';
    }

    private static function attr(string $value): string
    {
        return RenderHost::escapeAttribute($value);
    }

    /**
     * @internal Called by the extension bundle; hosts use the bundle.
     */
    public static function transform(Claim $claim): ?BlockExtension
    {
        $div = $claim->typedNode();
        if ($claim->form !== 'div' || !$div instanceof Div) {
            return null;
        }
        $panels = array_values(array_filter($div->children, static fn (object $n): bool => !$n instanceof Comment));
        $code = array_values(array_filter($panels, static fn (object $n): bool => $n instanceof CodeBlock));
        // Like tabs (C2-X-040): other blocks keep the div, so no authored content is dropped.
        if ($panels === [] || count($code) !== count($panels)) {
            return null;
        }

        return new BlockExtension([], 'carve.codeGroup', $div->children, '1', slots: new NodeSlots(['panels' => $code]));
    }

    /**
     * The code block of a panel; a transform such as codeCallouts may have replaced it by a node with it as fallback.
     */
    private static function codeOf(TypedNode $node): ?CodeBlock
    {
        if ($node instanceof CodeBlock) {
            return $node;
        }
        $code = $node instanceof BlockExtension && count($node->fallback) === 1 ? $node->fallback[0] : null;
        if (!$code instanceof CodeBlock) {
            return null;
        }

        return $node->attrs === null ? $code : $code->withAttrs($node->attrs);
    }

    /**
     * @return array<int, array{
     *     block: \MarkupCarve\Carve\Ast\Generated\CodeBlock,
     *     node: \MarkupCarve\Carve\Ast\Generated\CodeBlock|\MarkupCarve\Carve\Ast\Generated\BlockExtension,
     *     label: string,
     *     selected: bool,
     * }>
     */
    private static function panels(TypedNode $node, RenderHost $host): array
    {
        $panels = [];
        foreach ($node instanceof BlockExtension ? $node->slots?->items['panels'] ?? [] : [] as $child) {
            $block = self::codeOf($child);
            if ($block === null || (!$child instanceof CodeBlock && !$child instanceof BlockExtension)) {
                continue;
            }
            $label = self::label($block, $host) ?? 'Code ' . (count($panels) + 1);
            $panels[] = ['block' => $block, 'node' => $child, 'label' => $label, 'selected' => false];
        }
        $marked = 0;
        foreach ($panels as $at => $panel) {
            if (self::hasKey($panel['block']->attrs, 'selected')) {
                $marked = $at;

                break;
            }
        }
        if (isset($panels[$marked])) {
            $panels[$marked]['selected'] = true;
        }

        return $panels;
    }

    /**
     * The bracket label, then the quoted title, then the language.
     */
    private static function label(CodeBlock $block, RenderHost $host): ?string
    {
        $labels = [
            trim($block->groupLabel ?? ''),
            $block->title === null ? '' : trim(($host->plainText)($block->title)),
            $block->syntax ?? '',
        ];
        foreach ($labels as $label) {
            if ($label !== '') {
                return $label;
            }
        }

        return null;
    }

    private static function hasKey(?Attributes $attrs, string $name): bool
    {
        foreach ($attrs->keyValues ?? [] as [$key]) {
            if ($key === $name) {
                return true;
            }
        }

        return false;
    }

    private static function withoutSelected(CodeBlock|BlockExtension $node): CodeBlock|BlockExtension
    {
        if (!self::hasKey($node->attrs, 'selected')) {
            return $node;
        }
        $rest = array_filter($node->attrs->keyValues ?? [], static fn (array $p): bool => $p[0] !== 'selected');

        return $node->withAttrs(AuthorAttrs::withPairs($node->attrs, $rest));
    }
}
