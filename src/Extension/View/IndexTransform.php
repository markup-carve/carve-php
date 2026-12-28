<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension\View;

use MarkupCarve\Carve\Ast\Enum\BulletChar;
use MarkupCarve\Carve\Ast\Enum\DirectiveKind;
use MarkupCarve\Carve\Ast\Enum\ListSpacing;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Directive;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\SnippetDefinition;
use MarkupCarve\Carve\Ast\Node\Superscript;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\JsonValue;
use MarkupCarve\Carve\Ast\Value\ListNodeMarkerBullet;
use MarkupCarve\Carve\EngineOptions;
use MarkupCarve\Carve\Extension\IndexTerms;
use MarkupCarve\Carve\Html\Typed\TypedFileScopes;
use MarkupCarve\Carve\Html\Typed\TypedPlainText;
use MarkupCarve\Carve\Html\Typed\TypedViewScope;
use MarkupCarve\Carve\Option\HeadingIds;
use MarkupCarve\Carve\Resolve\Slug;
use function count;
use function strlen;

/**
 * `IndexTerms::bundle()`: each counted `carve.indexTerm` marker takes an id, and each `::: index` directive becomes
 * `carve.index` with the sorted terms and back-links to their uses, within an output budget.
 *
 * @internal
 */
final readonly class IndexTransform implements ScopedViewTransform, BuildsFallbacks, ReadsOptions
{
    /**
     * @var int
     */
    private const BUDGET_BYTES = 1000000;

    /**
     * @var int
     */
    private const BUDGET_FACTOR = 8;

    private ViewApparatus $apparatus;

    private ViewEdit $edit;

    private EngineOptions $options;

    public function __construct(
        private string $backrefLabel,
        private CoreFallback $fallback = new CoreFallback(),
        ?EngineOptions $options = null,
    ) {
        $this->options = $options ?? EngineOptions::from([]);
        $this->apparatus = new ViewApparatus($fallback);
        $this->edit = new ViewEdit();
    }

    public function withFallback(CoreFallback $fallback): self
    {
        return new self($this->backrefLabel, $fallback, $this->options);
    }

    public function withOptions(EngineOptions $options): self
    {
        return new self($this->backrefLabel, $this->fallback, $options);
    }

    public function transform(Document $view): Document
    {
        return $this->transformIn($view, null, new ViewTypography());
    }

    public function transformIn(Document $view, ?IncludeScope $scope, ViewTypography $typography): Document
    {
        $entries = new IndexEntries();
        $view = $this->marked($view, $entries, $typography->plain());
        if ($entries->isEmpty()) {
            return $view;
        }
        $budget = new IndexBudget(max(self::BUDGET_BYTES, self::BUDGET_FACTOR * ($view->srcByteLength ?? 0)));
        $files = new TypedFileScopes($view);
        $headings = new IndexHeadings($view, $entries->shown(), $typography->plain(), $this->options);
        $claimed = false;
        $claim = function (Node $node) use ($entries, $files, $headings, $budget, $typography, &$claimed): Node|false|null {
            if (!$node instanceof Directive || $node->kind !== DirectiveKind::Index) {
                return null;
            }
            $list = $budget->spent()
                ? null : $this->indexList($entries, $files->of($node)->referenceScope(), $headings, $budget, $typography);
            if ($list === null) {
                return false;
            }
            $claimed = true;
            $body = $this->edit->copies([$node])[0]->withChildren([...$this->edit->copies($node->children), $list]);

            return $this->apparatus->claimDirective(IndexTerms::INDEX, $node, [$body]);
        };
        $view = $this->apparatus->walk($view, $claim);

        return $claimed ? $this->apparatus->declared($view, IndexTerms::INDEX) : $view;
    }

    /**
     * Gives each counted marker its id. A marker in a note is not counted: the note may render elsewhere or not at all.
     * C2-N-090: a snippet definition renders nothing, so its markers count where a use copies them.
     */
    private function marked(Document $view, IndexEntries $entries, TypedPlainText $plain): Document
    {
        $pool = $this->apparatus->ids($view);

        return $this->apparatus->walk($view, function (Node $node) use ($entries, $pool, $plain): Node|false|null {
            if ($node instanceof Footnote || $node instanceof InlineFootnote || $node instanceof SnippetDefinition) {
                return false;
            }
            if (!$node instanceof InlineExtension || $node->name !== IndexTerms::MARKER) {
                return null;
            }
            $term = $this->edit->inlines($node->slots->items['term'] ?? []);
            $slug = Slug::of($plain->of($term), HeadingIds::Lower);
            $id = $pool->fresh('idx-' . $slug . '-' . ($entries->uses($slug) + 1));
            $entries->add($slug, $id, $entries->uses($slug) === 0 ? $this->display($term) : []);

            return $node->withProps(new JsonValue((string)json_encode(['id' => $id], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));
        });
    }

    /**
     * The term as an entry shows it. Its ids stay at the marker.
     *
     * @param list<\MarkupCarve\Carve\Ast\InlineContent> $term
     *
     * @return list<\MarkupCarve\Carve\Ast\InlineContent>
     */
    private function display(array $term): array
    {
        return $this->apparatus->withoutIds($this->apparatus->coreInlines($term), InlineContent::class);
    }

    private function indexList(
        IndexEntries $entries,
        TypedViewScope $file,
        IndexHeadings $headings,
        IndexBudget $budget,
        ViewTypography $typography,
    ): ?ListNode {
        $plain = $typography->plain();
        $items = [];
        foreach ($entries->sorted() as $entry) {
            if (!$budget->spend(strlen($plain->of($entry->display)) + $entry->bytes($file, $headings, $this->options) + 10)) {
                break;
            }
            $items[] = new ListItem([new Paragraph($this->line($entry, $budget, $typography->written()))]);
            if ($budget->spent()) {
                break;
            }
        }
        if ($items === []) {
            return null;
        }

        $marker = new ListNodeMarkerBullet(BulletChar::Hyphen);

        return new ListNode($items, $marker, ListSpacing::Tight, new Attributes(classes: ['index']));
    }

    /**
     * One line of the index: the term and a back-link per use, drawn from the budget until it runs out.
     *
     * @return list<\MarkupCarve\Carve\Ast\InlineContent>
     */
    private function line(IndexEntry $entry, IndexBudget $budget, TypedPlainText $written): array
    {
        $label = $this->backrefLabel . ' ' . $written->of($entry->display);
        $line = [...$this->edit->copies($entry->display), $this->edit->text(' ')];
        $total = count($entry->ids);
        foreach ($entry->ids as $at => $id) {
            if (!$budget->spend(strlen($id) + strlen($label) + 80)) {
                break;
            }
            if ($at > 0) {
                $line[] = $this->edit->text(' ');
            }
            // The back-link is named by what it visibly says, the term and its number among several.
            $children = [$this->edit->text('↩')];
            if ($total > 1) {
                $children[] = new Superscript([$this->edit->text((string)($at + 1))]);
            }
            $name = $total === 1 ? $label : $label . ' ' . ($at + 1);
            $line[] = new Link($children, '#' . $id, attrs: new Attributes(classes: ['index-backref'], keyValues: [['aria-label', $name]]));
        }

        return $line;
    }
}
