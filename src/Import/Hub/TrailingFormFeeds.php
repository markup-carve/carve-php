<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Node\Block\AbstractBlock;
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

    private static ?bool $stripped = null;

    /**
     * @param bool $gfm Whether a task box may stand before the form feeds.
     * @param \League\CommonMark\Parser\InlineParserEngineInterface|null $engine Parses the content first, unless it is parsed already.
     */
    public function __construct(private bool $gfm, private ?InlineParserEngineInterface $engine = null)
    {
    }

    /**
     * Restore them in the document this parser has just read, before any other pass sees the tree.
     */
    public static function restore(MarkdownParser $parser, bool $gfm): void
    {
        if (!self::stripped()) {
            return;
        }
        $restorer = new self($gfm);
        $closed = (new ReflectionProperty(MarkdownParser::class, 'closedBlockParsers'))->getValue($parser);
        foreach (is_array($closed) ? $closed : [] as $block) {
            // A table parser builds its rows here, so it must not run twice; it restores its cells itself.
            if ($block instanceof BlockContinueParserWithInlinesInterface && !$block instanceof BudgetTableParser) {
                $block->parseInlines($restorer);
            }
        }
    }

    public function parse(string $contents, AbstractBlock $block): void
    {
        $this->engine?->parse($contents, $block);
        if (!str_contains($contents, "\f") || !self::stripped()) {
            return;
        }
        $parsed = ltrim(rtrim($contents, self::SPACE . "\f"), self::SPACE);
        $tail = substr(trim($contents, self::SPACE), strlen($parsed));
        if ($tail === '') {
            return;
        }
        if ($this->gfm) {
            TaskMarkerParser::markBeforeFormFeeds($block, $parsed, $tail);
        }
        $last = $block->lastChild();
        if ($last instanceof Text) {
            $last->append($tail);
        } else {
            $block->appendChild(new Text($tail));
        }
    }

    private static function stripped(): bool
    {
        if (self::$stripped === null) {
            $environment = new Environment();
            $environment->addExtension(new CommonMarkCoreExtension());
            $text = StringContainerHelper::getChildText((new MarkdownParser($environment))->parse("a\f"));
            self::$stripped = !str_contains($text, "\f");
        }

        return self::$stripped;
    }
}
