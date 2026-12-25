<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Environment\EnvironmentAwareInterface;
use League\CommonMark\Environment\EnvironmentInterface;
use League\CommonMark\Extension\CommonMark\Node\Inline\AbstractWebResource;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\CommonMark\Parser\Inline\CloseBracketParser;
use League\CommonMark\Extension\Table\TableCell;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;
use League\CommonMark\Parser\Cursor;
use League\CommonMark\Parser\Inline\InlineParserInterface;
use League\CommonMark\Parser\Inline\InlineParserMatch;
use League\CommonMark\Parser\InlineParserContext;
use League\CommonMark\Util\LinkParserHelper;
use League\CommonMark\Util\RegexHelper;
use WeakReference;

/**
 * The library's link parser, with an inline link's destination and title read again from its source: escapes and
 * references in one pass (carve#7028), an explicit empty title kept (carve#7071), and the destination as authored
 * (carve#7461). With `$recovers`, it first tries the 0.1 recovery of a destination CommonMark refuses (carve#7054).
 *
 * @internal
 */
final class InlineLinkParser implements InlineParserInterface, EnvironmentAwareInterface
{
    /**
     * @var string
     */
    public const BRACKETED = 'carveBracketed';

    private CloseBracketParser $inner;

    private ?LinkRecovery $recovery = null;

    private BracketWrap $wrap;

    /**
     * @var \WeakReference<\League\CommonMark\Parser\Cursor>|null
     */
    private ?WeakReference $cursor = null;

    private ?ParenRuns $runs = null;

    /**
     * @param bool $recovers Whether refused GFM destinations are recovered.
     * @param bool $controls Whether the input holds a control character, which no bare destination may.
     * @param \MarkupCarve\Carve\Import\Hub\GfmAssessments|null $assessments Told which links are bracketed and which
     *   line endings a link tail consumed.
     * @param \MarkupCarve\Carve\Import\Hub\GfmReferences|null $references
     * @param \MarkupCarve\Carve\Import\Hub\DotlessLabels|null $dotless Where the input can hold a dotless i.
     */
    public function __construct(
        private bool $recovers,
        private bool $controls,
        private ?GfmAssessments $assessments,
        private ?GfmReferences $references,
        private ?DotlessLabels $dotless,
    ) {
        $this->inner = new CloseBracketParser();
    }

    public function setEnvironment(EnvironmentInterface $environment): void
    {
        $this->inner->setEnvironment($environment);
        $this->wrap = new BracketWrap($environment);
        if ($this->recovers) {
            $this->recovery = new LinkRecovery($this->wrap);
        }
    }

    public function getMatchDefinition(): InlineParserMatch
    {
        return InlineParserMatch::string(']');
    }

    public function parse(InlineParserContext $context): bool
    {
        $this->prepareReferences($context);
        $cursor = $context->getCursor();
        $start = $cursor->getBytePosition();
        $block = $context->getContainer();
        if ($this->controls && $cursor->peek() === '(' && $this->runs($cursor)->hasControl($start + 1)) {
            if (!$this->shortcut($context)) {
                $context->getDelimiterStack()->removeBracket();
                $this->unparsed($block, $cursor);
            }

            return true;
        }
        if ($this->recovery !== null && $cursor->peek() === '(' && $this->recovery->parse($context, $this->runs($cursor))) {
            $link = $block->lastChild();
            $this->markBracketed($link);
            if ($this->assessments !== null && $link !== null) {
                $this->assessments->bracketed[$link] = true;
            }

            return true;
        }
        if (!$this->inner->parse($context)) {
            $this->unparsed($block, $cursor);

            return true;
        }
        $link = $block->lastChild();
        $this->markBracketed($link);
        if ($this->assessments !== null && $link instanceof Link) {
            $this->assessments->bracketed[$link] = true;
        }
        $source = substr($cursor->getLine(), $start, $cursor->getBytePosition() - $start);
        if ($this->assessments !== null && ($link instanceof Link || $link instanceof Image) && str_contains($source, "\n")) {
            $this->assessments->consumed[$link] = substr_count($source, "\n");
        }
        if (($link instanceof Link || $link instanceof Image) && $link->data->has('reference')) {
            $link->data->set(GfmReferences::FORM, self::referenceForm($source, $cursor->getLine(), $start));
        }
        if (!($link instanceof Link || $link instanceof Image) || !str_starts_with($source, '](')) {
            return true;
        }
        if (self::needsRereading($source)) {
            self::reread($link, substr($source, 2));
        }
        if (str_contains($link->getUrl(), '%')) {
            $authored = AuthoredDestinations::readDestination($cursor->getLine(), $start + 2);
            $url = $authored === null ? $link->getUrl() : AuthoredDestinations::spelled($authored);
            // A pipe in a cell was escaped in the row; a reference to one was not.
            $escapedPipe = $authored !== null && $block instanceof TableCell && str_contains($authored, '|');
            $link->setUrl($escapedPipe ? str_replace('|', '%7C', $url) : $url);
        }

        return true;
    }

    private function prepareReferences(InlineParserContext $context): void
    {
        $this->references?->author();
        $this->dotless?->alias($context);
    }

    /**
     * The brackets as a shortcut reference, where the tail behind them is no destination.
     */
    private function shortcut(InlineParserContext $context): bool
    {
        $cursor = $context->getCursor();
        $opener = $context->getDelimiterStack()->getLastBracket();
        if ($opener === null || $opener->hasNext() || (!$opener->isImage() && !$opener->isActive())) {
            return false;
        }
        $length = $cursor->getPosition() - $opener->getPosition();
        $reference = $length > 999 ? null : $context->getReferenceMap()->get($cursor->getSubstring($opener->getPosition(), $length));
        if ($reference === null) {
            return false;
        }
        $cursor->advance();
        $link = $this->wrap->wrap($context, $opener, $reference->getDestination(), $reference->getTitle());
        $link->data->set('reference', $reference);
        $link->data->set(GfmReferences::FORM, 'collapsed');
        $this->markBracketed($link);
        if ($this->assessments !== null && $link instanceof Link) {
            $this->assessments->bracketed[$link] = true;
        }

        return true;
    }

    private function runs(Cursor $cursor): ParenRuns
    {
        if ($this->cursor?->get() !== $cursor) {
            $this->cursor = WeakReference::create($cursor);
            $this->runs = null;
        }

        return $this->runs ??= new ParenRuns($cursor->getLine());
    }

    /**
     * Adds the `]` as the engine adds an unparsed character; the library parser after this one must not read it again.
     */
    private function unparsed(Node $block, Cursor $cursor): void
    {
        $last = $block->lastChild();
        if ($last instanceof Text && !$last->data->has('delim')) {
            $last->append(']');
        } else {
            $block->appendChild(new Text(']'));
        }
        $cursor->advance();
    }

    private function markBracketed(?Node $node): void
    {
        if ($node instanceof Link) {
            $node->data->set(self::BRACKETED, true);
        }
    }

    /**
     * The authored form of a reference; a shortcut followed by `(` is written collapsed, or it would read as a resource.
     */
    private static function referenceForm(string $source, string $line, int $start): string
    {
        if (str_starts_with($source, '][]')) {
            return 'collapsed';
        }
        if (str_starts_with($source, '][')) {
            return 'full';
        }

        return ($line[$start + 1] ?? '') === '(' ? 'collapsed' : 'shortcut';
    }

    private static function needsRereading(string $source): bool
    {
        return (str_contains($source, '\\') && str_contains($source, '&'))
            || preg_match('/(?:""|\'\'|\(\))[ \t\n]*\)\z/', $source) === 1;
    }

    private static function reread(AbstractWebResource $link, string $source): void
    {
        $cursor = new Cursor(Entities::escapesAsReferences($source));
        $cursor->advanceToNextNonSpaceOrNewline();
        $url = LinkParserHelper::parseLinkDestination($cursor);
        if ($url === null) {
            return;
        }
        $cursor->advanceToNextNonSpaceOrNewline();
        $previous = $cursor->peek(-1);
        $title = $previous !== null && preg_match(RegexHelper::REGEX_WHITESPACE_CHAR, $previous) === 1
            ? LinkParserHelper::parseLinkTitle($cursor)
            : null;
        $link->setUrl($url);
        if ($link instanceof Link || $link instanceof Image) {
            $link->setTitle($title);
        }
        if ($title === '') {
            $link->data->set('attributes/title', '');
        }
    }
}
