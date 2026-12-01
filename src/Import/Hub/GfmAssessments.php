<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\CommonMark\Node\Block\BlockQuote;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\CommonMark\Node\Block\HtmlBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\IndentedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\ListBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\ThematicBreak;
use League\CommonMark\Extension\CommonMark\Node\Inline\Code;
use League\CommonMark\Extension\CommonMark\Node\Inline\Emphasis;
use League\CommonMark\Extension\CommonMark\Node\Inline\HtmlInline;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\CommonMark\Node\Inline\Strong;
use League\CommonMark\Extension\Footnote\Node\Footnote;
use League\CommonMark\Extension\Footnote\Node\FootnoteRef;
use League\CommonMark\Extension\Strikethrough\Strikethrough;
use League\CommonMark\Extension\Table\Table;
use League\CommonMark\Extension\Table\TableRow;
use League\CommonMark\Extension\Table\TableSection;
use League\CommonMark\Node\Block\AbstractBlock;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Inline\Newline;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;
use League\CommonMark\Parser\Block\ParagraphParser;
use League\CommonMark\Parser\MarkdownParser;
use MarkupCarve\Carve\Html\UrlPolicy;
use MarkupCarve\Carve\Options;
use ReflectionProperty;
use WeakMap;

/**
 * The source constructs of a GFM import in the order and with the names carve-js reads from micromark (carve#7059):
 * each becomes one `import-assessment` entry with its source line, refined by `GfmAssessmentFinish` after the import.
 */
final class GfmAssessments
{
    /**
     * In source order: the micromark token name, the 1-based source line, the index of the enclosing paragraph entry,
     * the destination the construct points to (null when denied, absent when unknown) and the definition label.
     *
     * @var array<array{type: string, line: int, parent: int|null, denied?: bool, url?: string|null, label?: string}>
     */
    public array $entries = [];

    /**
     * @var array<class-string, string>
     */
    private const INLINES = [
        Strong::class => 'strong',
        Emphasis::class => 'emphasis',
        Strikethrough::class => 'strikethrough',
        Code::class => 'codeText',
        Image::class => 'image',
        HtmlInline::class => 'htmlText',
        FootnoteRef::class => 'gfmFootnoteCall',
        Math::class => 'mathText',
    ];

    private ?MarkdownParser $parser = null;

    private ?Options $policy = null;

    /**
     * @var array<string>|null
     */
    private ?array $lines = null;

    /**
     * Definitions by the line they start on, and the index of the next one to place.
     *
     * @var array<array{line: int, label: string, url: string}>
     */
    private array $definitions = [];

    private int $nextDefinition = 0;

    /**
     * @var \WeakMap<\League\CommonMark\Node\Block\Paragraph, int>
     */
    private WeakMap $definitionLines;

    /**
     * Line endings a code span or a link tail consumed, which the tree no longer holds.
     *
     * @var \WeakMap<\League\CommonMark\Node\Node, int>
     */
    public WeakMap $consumed;

    /**
     * The source line of each inline HTML node.
     *
     * @var \WeakMap<\League\CommonMark\Node\Node, int>
     */
    private WeakMap $htmlLines;

    /**
     * Links the bracket parser built, as opposed to autolinks.
     *
     * @var \WeakMap<\League\CommonMark\Node\Node, true>
     */
    public WeakMap $bracketed;

    /**
     * @param string $source The input the library parses.
     * @param int $lineOffset The lines of frontmatter in front of it.
     * @param string|null $frontmatter The micromark token of that frontmatter: `yaml` or `toml`.
     */
    public function __construct(private string $source, private int $lineOffset, ?string $frontmatter = null)
    {
        $this->definitionLines = new WeakMap();
        $this->consumed = new WeakMap();
        $this->htmlLines = new WeakMap();
        $this->bracketed = new WeakMap();
        if ($frontmatter !== null) {
            $this->entries[] = ['type' => $frontmatter, 'line' => 1, 'parent' => null];
        }
    }

    /**
     * The source line of an inline HTML node, once the tree is read.
     */
    public function lineOf(Node $node): ?int
    {
        return $this->htmlLines[$node] ?? null;
    }

    public function attach(MarkdownParser $parser): void
    {
        $this->parser = $parser;
    }

    public function onDocumentParsed(DocumentParsedEvent $event): void
    {
        $this->readDefinitions();
        $this->walkBlocks($event->getDocument());
        $this->placeDefinitions(PHP_INT_MAX);
    }

    /**
     * The definitions of every closed paragraph, including those the library removed because only definitions
     * remained, with the line each one starts on.
     */
    private function readDefinitions(): void
    {
        if ($this->parser === null || !str_contains($this->source, ']:')) {
            return;
        }
        $closed = (new ReflectionProperty(MarkdownParser::class, 'closedBlockParsers'))->getValue($this->parser);
        foreach (is_array($closed) ? $closed : [] as $parser) {
            if (!$parser instanceof ParagraphParser) {
                continue;
            }
            $references = [];
            foreach ($parser->getReferences() as $reference) {
                $references[] = $reference;
            }
            if ($references !== []) {
                $this->paragraphDefinitions($parser, $references);
            }
        }
        usort($this->definitions, static fn (array $a, array $b): int => $a['line'] <=> $b['line']);
    }

    /**
     * @param \League\CommonMark\Parser\Block\ParagraphParser $parser
     * @param array<\League\CommonMark\Reference\ReferenceInterface> $references
     */
    private function paragraphDefinitions(ParagraphParser $parser, array $references): void
    {
        $block = $parser->getBlock();
        $start = (int)$block->getStartLine();
        $content = $parser->getContentString();
        $total = (int)$block->getEndLine() - $start + 1;
        $kept = $content === '' ? 0 : substr_count(rtrim($content, "\n"), "\n") + 1;
        $span = max(1, $total - $kept);
        $this->definitionLines[$block] = $span;
        $starts = count($references) === $span ? range($start, $start + $span - 1) : $this->definitionStarts($start, $span);
        foreach ($references as $index => $reference) {
            $this->definitions[] = [
                'line' => $starts[$index] ?? $start,
                'label' => $reference->getLabel(),
                'url' => $reference->getDestination(),
            ];
        }
    }

    /**
     * The lines of a definition run that open a definition.
     *
     * @return array<int>
     */
    private function definitionStarts(int $start, int $span): array
    {
        $lines = $this->lines();
        $starts = [];
        for ($line = $start; $line < $start + $span; $line++) {
            $text = $lines[$line - 1] ?? '';
            if (preg_match('/\A[ \t>]*(?:(?:[-+*]|[0-9]{1,9}[.)])[ \t]+)*\[(?:[^\]\\\\]|\\\\.)*\]:/', $text) === 1) {
                $starts[] = $line;
            }
        }

        return $starts;
    }

    private function allowed(string $url): bool
    {
        $this->policy ??= Options::from([]);

        return UrlPolicy::passes($url, $this->policy);
    }

    /**
     * @return array<string>
     */
    private function lines(): array
    {
        return $this->lines ??= preg_split('/\r\n|\r|\n/', $this->source) ?: [];
    }

    private function placeDefinitions(int $before): void
    {
        while (isset($this->definitions[$this->nextDefinition]) && $this->definitions[$this->nextDefinition]['line'] < $before) {
            $definition = $this->definitions[$this->nextDefinition++];
            $this->entries[] = [
                'type' => 'definition',
                'line' => $definition['line'] + $this->lineOffset,
                'parent' => null,
                'denied' => !$this->allowed($definition['url']),
                'label' => $definition['label'],
                'url' => $definition['url'],
            ];
        }
    }

    /**
     * @param string $type
     * @param int $line
     * @param int|null $parent
     * @param array{url?: string|null} $extra
     */
    private function add(string $type, int $line, ?int $parent, array $extra = []): int
    {
        if (isset($this->definitions[$this->nextDefinition])) {
            $this->placeDefinitions($line + 1);
        }
        $entry = ['type' => $type, 'line' => $line + $this->lineOffset, 'parent' => $parent];
        if (array_key_exists('url', $extra)) {
            $entry['url'] = $extra['url'];
        }
        $this->entries[] = $entry;

        return count($this->entries) - 1;
    }

    private function walkBlocks(Node $node): void
    {
        foreach ($node->children() as $child) {
            $this->walkBlock($child);
        }
    }

    private function walkBlock(Node $node): void
    {
        $line = $node instanceof AbstractBlock ? (int)$node->getStartLine() : 0;
        if ($node instanceof Paragraph) {
            $first = $line + ($this->definitionLines[$node] ?? 0);
            $this->placeDefinitions($first);
            $this->walkInlines($node, $first, $this->add('paragraph', $first, null));

            return;
        }
        if ($node instanceof Heading) {
            $this->addHeading($line);
            $this->walkInlines($node, $line, null);

            return;
        }
        if ($node instanceof Table) {
            $this->add('table', $line, null);
            $this->walkTable($node, $line);

            return;
        }
        $type = self::blockType($node);
        if ($type !== null) {
            $this->add($type, $line, null);
        }
        $this->walkBlocks($node);
    }

    private function addHeading(int $line): void
    {
        $text = $this->lines()[$line - 1] ?? '';
        $atx = preg_match('/\A[ \t>]*(?:(?:[-+*]|[0-9]{1,9}[.)])[ \t]+)*#{1,6}(?:[ \t]|\z)/', $text) === 1;
        $this->add($atx ? 'atxHeading' : 'setextHeading', $line, null);
    }

    private static function blockType(Node $node): ?string
    {
        return match (true) {
            $node instanceof BlockQuote => 'blockQuote',
            $node instanceof ListBlock => $node->getListData()->type === ListBlock::TYPE_ORDERED ? 'listOrdered' : 'listUnordered',
            $node instanceof FencedCode => 'codeFenced',
            $node instanceof IndentedCode => 'codeIndented',
            $node instanceof ThematicBreak => 'thematicBreak',
            $node instanceof HtmlBlock => 'htmlFlow',
            $node instanceof Footnote => 'gfmFootnoteDefinition',
            default => null,
        };
    }

    private function walkTable(Table $table, int $line): void
    {
        $row = 0;
        foreach ($table->children() as $section) {
            if (!$section instanceof TableSection) {
                continue;
            }
            foreach ($section->children() as $tableRow) {
                if (!$tableRow instanceof TableRow) {
                    continue;
                }
                $at = $line + ($row === 0 ? 0 : $row + 1);
                foreach ($tableRow->children() as $cell) {
                    $this->walkInlines($cell, $at, null);
                }
                $row++;
            }
        }
    }

    /**
     * The inline constructs under a block, each on the line the breaks before it reach.
     */
    private function walkInlines(Node $block, int $line, ?int $parent): void
    {
        $breaks = 0;
        $this->inlines($block, $line, $parent, $breaks);
    }

    private function inlines(Node $node, int $line, ?int $parent, int &$breaks): void
    {
        for ($child = $node->firstChild(); $child !== null; $child = $child->next()) {
            if ($child instanceof Text) {
                continue;
            }
            $type = self::INLINES[$child::class] ?? null;
            if ($type === null) {
                $type = $this->otherInline($child, $line + $breaks);
            }
            if ($type !== null) {
                $plain = $type === 'codeText' || $type === 'strong' || $type === 'emphasis';
                $this->add($type, $line + $breaks, $parent, $plain ? [] : $this->destination($child));
            }
            if ($child instanceof MarkdownDialectInline) {
                $this->dialectInlines($child, $line + $breaks, $parent);
                $breaks += $child->sourceLines;
            }
            if ($child instanceof Newline) {
                $breaks++;
            } elseif ($child instanceof HtmlInline) {
                $this->htmlLines[$child] = $line + $breaks + $this->lineOffset;
                $breaks += substr_count($child->getLiteral(), "\n");
            }
            if ($child->firstChild() !== null) {
                $this->inlines($child, $line, $parent, $breaks);
            }
            $breaks += $this->consumed[$child] ?? 0;
        }
    }

    private function dialectInlines(MarkdownDialectInline $node, int $line, ?int $parent): void
    {
        foreach ($node->assessments as $entry) {
            if ($entry['parent'] === null) {
                continue;
            }
            $extra = array_key_exists('url', $entry) ? ['url' => $entry['url']] : [];
            $this->add($entry['type'], $line + $entry['line'] - 1, $parent, $extra);
        }
    }

    /**
     * The token of an inline whose class alone does not name it.
     */
    private function otherInline(Node $node, int $line): ?string
    {
        if ($node instanceof Link) {
            return $this->linkType($node, $line);
        }
        if ($node instanceof Newline) {
            return $node->getType() !== Newline::HARDBREAK ? null
                : (str_ends_with(rtrim($this->lines()[$line - 1] ?? '', "\r"), '\\') ? 'hardBreakEscape' : 'hardBreakTrailing');
        }

        return null;
    }

    private function linkType(Link $link, int $line): string
    {
        if (isset($this->bracketed[$link])) {
            return 'link';
        }
        if ($link instanceof BareUrlLink) {
            return 'literalAutolink';
        }
        $first = $link->firstChild();
        $text = $first instanceof Text ? $first->getLiteral() : '';

        return str_contains($this->lines()[$line - 1] ?? '', '<' . $text . '>') ? 'autolink' : 'literalAutolink';
    }

    /**
     * @return array{url?: string|null}
     */
    private function destination(Node $node): array
    {
        if ($node instanceof Link || $node instanceof Image) {
            $url = $node->getUrl();

            return ['url' => $this->allowed($url) ? $url : null];
        }
        if ($node instanceof FootnoteRef) {
            return ['url' => $node->getReference()->getLabel()];
        }

        return [];
    }
}
