<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\AbbreviationDef;
use MarkupCarve\Carve\Ast\Node\Admonition;
use MarkupCarve\Carve\Ast\Node\Autolink;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\Caption;
use MarkupCarve\Carve\Ast\Node\CaptionNumber;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\CitationDefinition;
use MarkupCarve\Carve\Ast\Node\CitationGroup;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\CriticComment;
use MarkupCarve\Carve\Ast\Node\DefinitionDescription;
use MarkupCarve\Carve\Ast\Node\DefinitionList;
use MarkupCarve\Carve\Ast\Node\DefinitionTerm;
use MarkupCarve\Carve\Ast\Node\Directive;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\FigureGroup;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\Frontmatter;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\LeafExtension;
use MarkupCarve\Carve\Ast\Node\Line;
use MarkupCarve\Carve\Ast\Node\LineBlock;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Ast\Node\LiteralInline;
use MarkupCarve\Carve\Ast\Node\Math;
use MarkupCarve\Carve\Ast\Node\Mention;
use MarkupCarve\Carve\Ast\Node\NonBreakingSpace;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\RawBlock;
use MarkupCarve\Carve\Ast\Node\RawInline;
use MarkupCarve\Carve\Ast\Node\Section;
use MarkupCarve\Carve\Ast\Node\SmartPunctuation;
use MarkupCarve\Carve\Ast\Node\SnippetDefinition;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Symbol;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableFoot;
use MarkupCarve\Carve\Ast\Node\TableHead;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\Node\Tag;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Node\ThematicBreak;
use MarkupCarve\Carve\Ast\Node\Xref;
use MarkupCarve\Carve\Ast\NodeSlotOrder;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Html\Typed\TypedIncludeText;
use MarkupCarve\Carve\Html\Typed\TypedPlainText;
use MarkupCarve\Carve\Html\UrlPolicy;
use MarkupCarve\Carve\Option\RenderProfile;

/**
 * Html\Profile for the exports of a readonly document (C2-H-160 to C2-H-178): which blocks and inlines a profile
 * admits, and the plain text of what it degrades.
 *
 * @internal
 */
final class TypedExportProfile
{
    /**
     * @var array<string, true>|null
     */
    private ?array $allowedBlock = null;

    /**
     * @var array<string, true>|null
     */
    private ?array $allowedInline = null;

    /**
     * @var array<string, true>
     */
    private array $deniedBlock;

    /**
     * @var array<string, true>
     */
    private array $deniedInline;

    private ?int $maxNesting;

    /**
     * The container level of each node, by object id, where the profile has a nesting limit (C2-H-166).
     *
     * @var array<int, int>
     */
    private array $level = [];

    private TypedPlainText $written;

    public function __construct(
        public readonly RenderProfile $name,
        private Options $o,
        Document $doc,
        private TypedXrefText $xrefs,
        private TypedMarkdownNodes $nodes,
        private TypedExportLosses $losses,
    ) {
        $spec = Tables::PROFILES[$name->value];
        if (isset($spec['allowed_block'])) {
            $this->allowedBlock = array_fill_keys($spec['allowed_block'], true);
        }
        if (isset($spec['allowed_inline'])) {
            $this->allowedInline = array_fill_keys($spec['allowed_inline'], true);
        }
        $this->deniedBlock = array_fill_keys($spec['denied_block'] ?? [], true);
        $this->deniedInline = array_fill_keys($spec['denied_inline'] ?? [], true);
        $this->maxNesting = isset($spec['max_nesting']) ? (int)$spec['max_nesting'] : null;
        $this->written = new TypedPlainText(!$o->smartTypography, $o->textQuotes());
        if ($this->maxNesting !== null) {
            $this->measure($doc);
        }
    }

    /**
     * Profile::measure(): the level of every node, one more inside each list, quote, div and admonition.
     */
    private function measure(Document $doc): void
    {
        $stack = [[$doc, 0]];
        while ($stack !== []) {
            [$node, $parent] = array_pop($stack);
            $level = $parent + ($node instanceof ListNode || $node instanceof BlockQuote || $node instanceof Div
                || $node instanceof Admonition ? 1 : 0);
            $this->level[spl_object_id($node)] = $level;
            foreach (NodeSlotOrder::BY_KIND[$node->type()->value] as $slot) {
                $value = str_contains($slot, '.') || !property_exists($node, $slot) ? null : $node->{$slot};
                foreach (is_array($value) ? $value : [$value] as $kid) {
                    if ($kid instanceof Node) {
                        $stack[] = [$kid, $level];
                    }
                }
            }
        }
    }

    private function tooDeep(Node $node): bool
    {
        // A list item shares its list's level and is never degraded on its own.
        return $this->maxNesting !== null && !$node instanceof ListItem
            && ($this->level[spl_object_id($node)] ?? 0) > $this->maxNesting;
    }

    /**
     * Exporter::allowsExportBlock(): Profile::allowsBlock() and the block type.
     */
    public function allowsBlock(Node $node): bool
    {
        $captioned = ($node instanceof Paragraph || $node instanceof CodeBlock || $node instanceof BlockQuote) && $node->caption !== null;
        $type = $captioned ? 'figure' : $node->type()->value;
        if (isset($this->deniedBlock[$type]) || $this->tooDeep($node)) {
            return false;
        }
        $allowed = $this->allowedBlock === null || isset($this->allowedBlock[$type])
            || (!$this->visible($node) && !$this->reportsSilent($node));

        return $allowed && $this->allowsBlockType($node->type()->value);
    }

    /**
     * Text::block() and Markdown::block() under the profile: the lines of each degraded paragraph of a block it does
     * not admit, no paragraph for a silent block, or null for a block the export writes.
     *
     * @return array<array<string>>|null
     */
    public function block(Node $node): ?array
    {
        if (!$this->allowsBlock($node)) {
            if (!$this->visible($node)) {
                $this->reportSilent($node);

                return [];
            }
            $this->degraded($node);

            return $this->degradedParagraphs($node);
        }
        if ($node instanceof Paragraph && !$this->visible($node)) {
            $this->reportSilent($node);

            return [];
        }

        return null;
    }

    /**
     * Exporter::reportSilentProfile(): a comment the profile does not admit, and a silent block it does not admit.
     */
    private function reportSilent(Node $node): void
    {
        foreach ($node instanceof Paragraph ? $node->children : [] as $child) {
            if ($child instanceof Comment && !$this->allowsInline($child)) {
                $this->degraded($child);
            }
        }
        if ($this->reportsSilent($node) && !$this->allowsBlock($node)) {
            $this->degraded($node);
        }
    }

    /**
     * Exporter::profileLoss().
     */
    public function degraded(Node $node): void
    {
        $this->losses->record($node, 'profile-construct-degraded', 'Degraded a construct the profile "' . $this->name->value
            . '" does not allow: ' . $node->type()->value . '.');
    }

    public function allowsBlockType(string $type): bool
    {
        return ($this->allowedBlock === null || isset($this->allowedBlock[$type])) && !isset($this->deniedBlock[$type]);
    }

    public function allowsType(string $type): bool
    {
        return ($this->allowedInline === null || isset($this->allowedInline[$type])) && !isset($this->deniedInline[$type]);
    }

    /**
     * C2-H-167: an autolink is allowed where `link` is.
     */
    public function allowsInline(Node&InlineContent $node): bool
    {
        $type = $node->type()->value;
        if ($node instanceof Autolink && $this->allowedInline !== null) {
            $allowed = isset($this->allowedInline[NodeType::Link->value]) || isset($this->allowedInline[$type]);
        } else {
            $allowed = $this->allowedInline === null || isset($this->allowedInline[$type]);
        }

        return $allowed && !isset($this->deniedInline[$type]) && !$this->tooDeep($node);
    }

    /**
     * C2-H-163: whether a link outside any other is written as its text because its destination is denied.
     */
    public function refuses(Autolink|Link $node): bool
    {
        return $this->name === RenderProfile::Comment && !UrlPolicy::passes($node->href ?? '', $this->o);
    }

    /**
     * HtmlRenderer::visible(): the kinds that write nothing at their place, and a paragraph of comments only.
     */
    public function visible(object $node): bool
    {
        if (
            $node instanceof Comment || $node instanceof Frontmatter || $node instanceof LinkReferenceDefinition
            || $node instanceof Footnote || $node instanceof AbbreviationDef || $node instanceof CitationDefinition
            || $node instanceof SnippetDefinition
        ) {
            return false;
        }

        return !$node instanceof Paragraph || !$this->onlyComments($node->children);
    }

    /**
     * HtmlRenderer::onlyComments(): only comments and breaks, and every hard break beside a line of comments only
     * (C2-H-019, C2-H-069).
     *
     * @param array<int, \MarkupCarve\Carve\Ast\InlineContent> $kids
     */
    private function onlyComments(array $kids): bool
    {
        $hard = false;
        foreach ($kids as $kid) {
            if ($kid instanceof HardBreak) {
                $hard = true;
            } elseif (!$kid instanceof Comment && !$kid instanceof SoftBreak) {
                return false;
            }
        }
        if (!$hard) {
            return true;
        }
        $kept = $kids;
        $count = count($kids);
        $lineStart = 0;
        for ($i = 0; $i <= $count; $i++) {
            if ($i < $count && $kids[$i] instanceof Comment) {
                continue;
            }
            // Between two breaks there are only comments, so a line of comments is one that is not empty.
            if ($i > $lineStart && $i < $count) {
                unset($kept[$i]);
            } elseif ($i > $lineStart && $i === $count && $lineStart > 0) {
                unset($kept[$lineStart - 1]);
            }
            $lineStart = $i + 1;
        }
        foreach ($kept as $kid) {
            if (!$kid instanceof Comment) {
                return false;
            }
        }

        return true;
    }

    /**
     * Profile::reportsSilentType(): the silent kinds still reported outside the profile; C2-H-178 exempts definitions
     * of abbreviations.
     */
    private function reportsSilent(object $node): bool
    {
        return $node instanceof Comment || $node instanceof LinkReferenceDefinition || $node instanceof Footnote
            || $node instanceof CitationDefinition || $node instanceof SnippetDefinition || $node instanceof Frontmatter;
    }

    /**
     * C2-H-165: the plain text a degraded inline node writes.
     */
    public function inlineText(InlineContent $node): string
    {
        return match (true) {
            $node instanceof NonBreakingSpace => "\u{00A0}",
            $node instanceof SoftBreak, $node instanceof HardBreak => ' ',
            $node instanceof Comment, $node instanceof CriticComment, $node instanceof CaptionNumber => '',
            $node instanceof Text => $node->value,
            $node instanceof FootnoteRef => '[^' . $node->key . ']',
            $node instanceof Symbol => ':' . $node->name . ':',
            $node instanceof Mention => '@' . $node->target,
            $node instanceof Tag => '#' . $node->name,
            $node instanceof Abbreviation => $node->key,
            $node instanceof CitationGroup => $node->raw,
            default => $this->inlineTextByType($node),
        };
    }

    private function inlineTextByType(InlineContent $node): string
    {
        return match (true) {
            $node instanceof Image => '[img: ' . ($node->alt ?? '') . ']',
            $node instanceof SmartPunctuation => $this->written->of([$node]),
            $node instanceof Autolink => $node->text ?? $node->href,
            $node instanceof Code, $node instanceof LiteralInline, $node instanceof Math, $node instanceof RawInline => $node->value,
            $node instanceof Xref => $node->href === null ? '</#' . $node->key . '>' : $this->xrefs->xrefText($node->key) ?? $node->key,
            $node instanceof InlineExtension => $this->childrenText($this->extensionView($node)),
            default => $this->childrenText($this->nodes->children($node) ?? []),
        };
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     */
    private function childrenText(array $nodes): string
    {
        $out = '';
        foreach ($nodes as $node) {
            $out .= $this->inlineText($node);
        }

        return $out;
    }

    /**
     * C2-X-032, C2-H-165: a qualified inline extension degrades to the text of its fallback.
     *
     * @return array<int, \MarkupCarve\Carve\Ast\InlineContent>
     */
    private function extensionView(InlineExtension $node): array
    {
        return str_contains($node->name, '.') && $node->fallback !== null ? $node->fallback : $node->children;
    }

    /**
     * Profile::degradedParagraphs(): the paragraphs of a degraded block, each a list of lines of plain text.
     *
     * @return array<array<string>>
     */
    private function degradedParagraphs(Node $node): array
    {
        $out = [];
        foreach ($this->texts($node) as $lines) {
            if ($lines !== [] && $lines !== ['']) {
                $out[] = $lines;
            }
        }

        return $out;
    }

    /**
     * Profile::degradedTexts(): the lines of each paragraph of a block, then of its caption. A table's rows stand in
     * one paragraph, one row a line.
     *
     * @return array<array<string>>
     */
    private function texts(object $node): array
    {
        $out = match (true) {
            $node instanceof Table => [$this->rows($node)],
            $node instanceof DefinitionList => $this->definitionTexts($node),
            $node instanceof BlockExtension => $this->extensionTexts($node),
            $node instanceof ListItem, $node instanceof DefinitionDescription, $node instanceof Footnote,
            $node instanceof FigureGroup, $node instanceof Section, $node instanceof Caption,
            $node instanceof TableCell => $this->blockList($node->children),
            default => [[$this->plainOf($node)]],
        };
        $caption = $this->nodes->captionOf($node);
        if ($caption === null) {
            return $out;
        }
        foreach ($caption->children as $block) {
            $out[] = [$this->blockInlineText($this->captionInlines($block))];
        }

        return $out;
    }

    /**
     * @return array<array<string>>
     */
    private function definitionTexts(DefinitionList $node): array
    {
        $out = [];
        foreach ($node->children as $child) {
            if ($child instanceof DefinitionTerm) {
                $out[] = [$this->blockInlineText($child->children)];
            } elseif ($child instanceof DefinitionDescription) {
                array_push($out, ...$this->blockList($child->children));
            }
        }

        return $out;
    }

    /**
     * @param array<object> $blocks
     *
     * @return array<array<string>>
     */
    private function blockList(array $blocks): array
    {
        $out = [];
        foreach ($blocks as $block) {
            if ($this->visible($block)) {
                array_push($out, ...$this->texts($block));
            }
        }

        return $out;
    }

    /**
     * The fallback of a list table does not hold its caption, so it degrades as the div it claimed.
     *
     * @return array<array<string>>
     */
    private function extensionTexts(BlockExtension $node): array
    {
        $caption = (new TypedListTableTitle())->caption($node);

        return $caption === [] ? $this->blockList($node->fallback) : [[$this->titledText($caption, $node->fallback)]];
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $title
     * @param array<object> $blocks
     */
    private function titledText(array $title, array $blocks): string
    {
        $parts = [$this->blockInlineText($title), $this->joined($blocks)];

        return implode(' ', array_filter($parts, static fn (string $part): bool => $part !== ''));
    }

    /**
     * Profile::plainOf(): the plain text of a block behind the mark of its kind.
     */
    private function plainOf(object $node): string
    {
        return match (true) {
            $node instanceof Paragraph, $node instanceof DefinitionTerm, $node instanceof CellParagraph, $node instanceof Line,
            $node instanceof LeafExtension => $this->blockInlineText($node->children),
            $node instanceof Div, $node instanceof Admonition, $node instanceof Directive
                => $this->titledText($node->title ?? [], $node->children),
            $node instanceof Heading => str_repeat('#', $node->level + $this->o->headingShift) . ' '
                . $this->blockInlineText($node->children),
            $node instanceof BlockQuote => $this->quoteText($node->children),
            default => $this->rarePlainOf($node),
        };
    }

    private function rarePlainOf(object $node): string
    {
        return match (true) {
            $node instanceof ListNode => $this->listText($node),
            $node instanceof Table => implode(' ', $this->rows($node)),
            $node instanceof ThematicBreak => '---',
            $node instanceof CodeBlock, $node instanceof RawBlock => rtrim($node->value, "\n"),
            $node instanceof BlockExtension
                => $this->titledText((new TypedListTableTitle())->caption($node), $node->fallback),
            $node instanceof IncludeNode => (new TypedIncludeText())->text($node),
            default => $this->joined($this->blockChildren($node)),
        };
    }

    /**
     * @param array<object> $blocks
     */
    private function quoteText(array $blocks): string
    {
        $text = $this->joined($blocks);

        return $text === '' ? '' : '> ' . $text;
    }

    private function listText(ListNode $list): string
    {
        $items = [];
        foreach ($list->children as $item) {
            $text = $this->joined($this->blockChildren($item));
            if ($text !== '') {
                $items[] = '- ' . $text;
            }
        }

        return implode(' ', $items);
    }

    /**
     * Profile::joined(): the texts of the visible blocks and their captions, joined by single spaces.
     *
     * @param array<object> $blocks
     */
    private function joined(array $blocks): string
    {
        $parts = [];
        foreach ($blocks as $block) {
            if (!$this->visible($block)) {
                continue;
            }
            $parts[] = $this->plainOf($block);
            foreach ($this->nodes->captionOf($block)->children ?? [] as $para) {
                $parts[] = $this->blockInlineText($this->captionInlines($para));
            }
        }

        return implode(' ', array_filter($parts, static fn (string $part): bool => $part !== ''));
    }

    /**
     * The plain text of each row, ` | ` between the cells a span does not cover.
     *
     * @return array<string>
     */
    private function rows(Table $table): array
    {
        $rows = [];
        foreach ($table->children as $group) {
            $groupRows = $group instanceof TableHead || $group instanceof TableBody || $group instanceof TableFoot ? $group->children : [];
            foreach ($groupRows as $row) {
                if (!$row instanceof TableRow) {
                    continue;
                }
                $cells = [];
                foreach ($row->children as $cell) {
                    if ($cell instanceof TableCell && $cell->span === null) {
                        $cells[] = $this->joined($cell->children);
                    }
                }
                $rows[] = implode(' | ', $cells);
            }
        }

        return $rows;
    }

    /**
     * Profile::blockInlineText(): C2-H-143 for each inline node, an image as its alt text in brackets.
     *
     * @param array<\MarkupCarve\Carve\Ast\InlineContent> $nodes
     */
    private function blockInlineText(array $nodes): string
    {
        $out = '';
        foreach ($nodes as $node) {
            // C2-H-143: an inline footnote has no text of its own.
            $children = $node instanceof InlineFootnote ? null : $this->nodes->children($node);
            $out .= match (true) {
                $node instanceof Image => '[img: ' . ($node->alt ?? '') . ']',
                $node instanceof RawInline, $node instanceof Xref, $node instanceof Symbol => $this->inlineText($node),
                $node instanceof InlineExtension => $node->name === 'index' ? '' : $this->blockInlineText($this->extensionView($node)),
                $children !== null => $this->blockInlineText($children),
                default => $this->written->of([$node]),
            };
        }

        return $out;
    }

    /**
     * The block children of a node that holds blocks or lines, empty for any other.
     *
     * @return array<object>
     */
    private function blockChildren(object $node): array
    {
        return match (true) {
            $node instanceof ListItem, $node instanceof DefinitionDescription, $node instanceof Footnote,
            $node instanceof FigureGroup, $node instanceof Section, $node instanceof Caption, $node instanceof TableCell,
            $node instanceof LineBlock, $node instanceof DefinitionList => $node->children,
            default => [],
        };
    }

    /**
     * @return array<int, \MarkupCarve\Carve\Ast\InlineContent>
     */
    private function captionInlines(object $block): array
    {
        return $block instanceof Paragraph ? $block->children : [];
    }
}
