<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Node\Block\AbstractBlock;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\StringContainerHelper;
use League\CommonMark\Parser\Block\BlockContinueParserWithInlinesInterface;
use League\CommonMark\Parser\InlineParserEngineInterface;
use League\CommonMark\Parser\MarkdownParser;
use ReflectionProperty;

/**
 * Puts back the form feeds league/commonmark 2.11.2 and later strip from the end of inline content (carve#7076).
 *
 * @internal
 */
final class TrailingFormFeeds implements InlineParserEngineInterface
{
    /**
     * @var string
     */
    private const SPACE = " \t\n\r\0\x0B";

    private ?bool $stripped = null;

    /**
     * @param bool $gfm Whether a task box may stand before the form feeds.
     * @param \League\CommonMark\Parser\InlineParserEngineInterface|null $engine Parses the content first, unless it is parsed already.
     */
    public function __construct(private bool $gfm, private ?InlineParserEngineInterface $engine = null)
    {
    }

    /**
     * A parser for this input that restores them before any other pass sees the tree.
     */
    public function parser(Environment $environment, string $input): MarkdownParser
    {
        $parser = new MarkdownParser($environment);
        if (str_contains($input, "\f")) {
            $environment->addEventListener(DocumentParsedEvent::class, fn () => $this->restore($parser), PHP_INT_MAX);
        }

        return $parser;
    }

    /**
     * Restore them in the document this parser has just read.
     */
    public function restore(MarkdownParser $parser): void
    {
        if (!$this->stripped()) {
            return;
        }
        $closed = (new ReflectionProperty(MarkdownParser::class, 'closedBlockParsers'))->getValue($parser);
        foreach (is_array($closed) ? $closed : [] as $block) {
            // A table parser builds its rows here, so it must not run twice; it restores its cells itself.
            if ($block instanceof BlockContinueParserWithInlinesInterface && !$block instanceof BudgetTableParser) {
                $block->parseInlines($this);
            }
        }
    }

    public function parse(string $contents, AbstractBlock $block): void
    {
        $this->engine?->parse($contents, $block);
        if (!str_contains($contents, "\f") || !$this->stripped()) {
            return;
        }
        $parsed = ltrim(rtrim($contents, self::SPACE . "\f"), self::SPACE);
        $tail = substr(trim($contents, self::SPACE), strlen($parsed));
        if ($tail === '') {
            return;
        }
        if ($this->gfm) {
            (new TaskMarkerParser())->markBeforeFormFeeds($block, $parsed, $tail);
        }
        $last = $block->lastChild();
        if ($last instanceof Text) {
            $last->append($tail);
        } else {
            $block->appendChild(new Text($tail));
        }
    }

    /**
     * Whether the installed library strips them.
     */
    private function stripped(): bool
    {
        return $this->stripped ??= !str_contains(StringContainerHelper::getChildText($this->probe()), "\f");
    }

    private function probe(): AbstractBlock
    {
        if ($this->engine === null) {
            return (new MarkdownParser(new Environment()))->parse("a\f");
        }
        // One table is one instance, and building an environment for each costs more than a cell.
        $probe = new Paragraph();
        $this->engine->parse("a\f", $probe);

        return $probe;
    }
}
