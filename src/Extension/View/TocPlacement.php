<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Enum\DirectiveKind;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Directive;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Value\JsonValue;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Extension\Toc;
use MarkupCarve\Carve\Json\DeepJson;
use MarkupCarve\Carve\Json\TreeEncoder;
use MarkupCarve\Carve\Writer\ReadonlyInput;
use function strlen;

/**
 * `Navigation::tocPlacement()`: each `toc` directive becomes `carve.tocPlacement`, with a list of the headings a
 * section wraps in its window. Repeated placements share one output budget (markup-carve/carve#7241).
 *
 * @internal
 */
final readonly class TocPlacement implements BuildsFallbacks
{
    /**
     * @var int
     */
    private const BUDGET_BYTES = 1_000_000;

    /**
     * @var int
     */
    private const BUDGET_FACTOR = 8;

    /**
     * @var array
     */
    /**
     * @var array<string, true>
     */
    private const WINDOW_KEYS = ['depth' => true, 'from' => true, 'to' => true];

    private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

    private ViewEdit $edit;

    public function __construct(private CoreFallback $fallback = new CoreFallback())
    {
        $this->edit = new ViewEdit();
    }

    public function withFallback(CoreFallback $fallback): self
    {
        return new self($fallback);
    }

    public function transform(Document $view): Document
    {
        $titles = new HeadingTitles(Toc::PLACEMENT);
        $entries = [];
        $directives = 0;
        ViewRewrite::document($view, function (Node $node, int $depth) use (&$entries, &$directives, $titles): ?array {
            if ($node instanceof Directive && $node->kind === DirectiveKind::Toc) {
                $directives++;
            }
            $id = $node instanceof Heading && $depth === 0 ? $this->edit->headingId($node) : null;
            if ($node instanceof Heading && $id !== null) {
                $entries[] = new TocEntry($node->level, $id, $titles->derivedInlines($node->children));
            }

            return null;
        }, false);
        if ($directives === 0) {
            return $view;
        }
        $view = $this->edit->declared($view, Toc::PLACEMENT, ['title', 'body', 'list']);
        $run = new TocPlacementRun($entries, $directives > 1, $this->budget($view, $directives));

        return ViewRewrite::document($view, function (Node $node, int $depth, ViewRewrite $walk) use ($run): ?array {
            if ($node instanceof Heading && $depth === 0) {
                $run->openLevel($node->level);
            }
            if (!$node instanceof Directive || $node->kind !== DirectiveKind::Toc) {
                return null;
            }
            // The authored body renders before this nav. Place the nested placements first, then charge this one.
            $fallbackBody = $this->edit->copies($node->children);
            $placed = $walk->descend($node);
            $directive = $placed instanceof Directive ? $placed : $node;
            $list = $run->listFor($this->window($directive), $depth, $this->authoredCost($directive));

            return [$this->place($directive, $list, $fallbackBody)];
        }, false, false);
    }

    /**
     * The entry bytes all placements of the view may write. One placement cannot amplify its headings across the
     * document; repeated ones need an independent upper bound because a supplied tree may claim any srcByteLength.
     */
    private function budget(Document $view, int $directives): int
    {
        $srcBytes = $view->srcByteLength ?? 0;
        // carve-js caps by the JSON of its view, which holds the positions of a parsed source.
        $sourceBytes = $directives === 1 || $srcBytes * self::BUDGET_FACTOR <= self::BUDGET_BYTES
            ? $srcBytes : min($srcBytes, strlen(TreeEncoder::canonical((new ReadonlyInput(jsonObjects: true))->tree($view))));

        return max(self::BUDGET_BYTES, self::BUDGET_FACTOR * $sourceBytes);
    }

    /**
     * The budget an authored directive's attributes, title and label take, measured as the directive spells them.
     */
    private function authoredCost(Directive $directive): int
    {
        if ($directive->attrs === null && $directive->title === null && $directive->groupLabel === null) {
            return 0;
        }
        $input = new ReadonlyInput(jsonObjects: true);
        $attrs = $directive->attrs === null ? null : array_filter([
            'id' => $directive->attrs->id,
            'classes' => $directive->attrs->classes ?? [],
            'keyValues' => $directive->attrs->keyValues ?? [],
        ]);
        $title = $directive->title === null ? null : array_map($input->subtree(...), $directive->title);

        return 6 * strlen((string)json_encode([$attrs, $title, $directive->groupLabel], self::JSON, DeepJson::DEPTH));
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function window(Directive $directive): array
    {
        $value = static function (string $name) use ($directive): ?int {
            foreach ($directive->attrs->keyValues ?? [] as [$key, $raw]) {
                if ($key === $name) {
                    return preg_match('/^\s*[+-]?\d+/', $raw, $m) === 1 ? (int)$m[0] : null;
                }
            }

            return null;
        };
        $from = $value('from');
        $to = $value('to');
        if ($from !== null || $to !== null) {
            $low = Toc::clamp($from);
            $high = Toc::clamp($to, 6);

            return $low <= $high ? [$low, $high] : [$high, $low];
        }

        return [1, Toc::clamp($value('depth'), 6)];
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Directive $directive
     * @param \MarkupCarve\Carve\Ast\Node\ListNode|null $list The generated list, or null when there is none or
     *   the budget is spent.
     * @param list<\MarkupCarve\Carve\Ast\BlockContent> $fallbackBody
     *
     * @return \MarkupCarve\Carve\Ast\Node\BlockExtension
     */
    private function place(Directive $directive, ?object $list, array $fallbackBody): BlockExtension
    {
        $attrs = $directive->attrs;
        $fallback = [];
        if ($directive->title !== null) {
            $fallback[] = new Paragraph([new Strong($this->edit->copies($directive->title))]);
        }
        array_push($fallback, ...$fallbackBody);
        // Both the registered renderer and the renderer-free fallback read the same bounded list; a render walks the
        // slots or the fallback, never both, so they share what holds no extension node.
        $slots = ['body' => $directive->children, 'list' => []];
        if ($list !== null) {
            $fallback[] = $list;
            $slots['list'] = [$list];
        }
        if ($directive->title !== null) {
            $slots['title'] = $directive->title;
        }
        $label = $directive->groupLabel === null
            ? null
            : new JsonValue((string)json_encode(['label' => $directive->groupLabel], self::JSON, DeepJson::DEPTH));
        $classes = ['toc', ...array_values(array_filter($attrs->classes ?? [], static fn (string $c): bool => $c !== 'toc'))];
        $pairs = array_values(array_filter($attrs->keyValues ?? [], static fn (array $p): bool => !isset(self::WINDOW_KEYS[$p[0]])));

        return new BlockExtension(
            [],
            Toc::PLACEMENT,
            $this->fallback->of($fallback, BlockContent::class),
            '1',
            props: $label,
            slots: new NodeSlots(array_map($this->edit->nodes(...), $slots)),
            attrs: $this->edit->attributes($attrs?->id, $classes, $pairs),
            pos: $directive->pos,
            dir: $directive->dir,
            lang: $directive->lang,
        );
    }
}
