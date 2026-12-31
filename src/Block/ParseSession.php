<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use MarkupCarve\Carve\Diagnostics\Findings;
use function strlen;

/**
 * The block pass (C2-B): one scan over the lines, a stack of open containers, one open leaf and
 * the facts about the lines directly above (C2-B-001).
 *
 * @internal
 */
final class ParseSession
{
    use ParseSessionLines;
    use ParseSessionContainers;
    use ParseSessionMarkers;
    use ParseSessionOpeners;
    use ParseSessionClosers;
    use PlusLines;

    /**
     * Leaves whose body is not read for blocks (C2-B-112, C2-B-114, C2-B-123).
     *
     * @var array<int, bool>
     */
    private const OPAQUE = [Frame::CODE => true, Frame::COMMENT_BLOCK => true, Frame::LINE_BLOCK => true, Frame::FRONTMATTER => true];

    /**
     * The containers whose body a comment-only line can end (C2-B-137).
     *
     * @var array<int, bool>
     */
    private const BODY_CONTAINER = [Frame::ITEM => true, Frame::DESC => true, Frame::FOOTNOTE => true, Frame::QUOTE => true];

    /**
     * Containers that count toward the depth cap (C2-B-190).
     *
     * @var array<int, bool>
     */
    public const COUNTED = [
        Frame::QUOTE => true, Frame::LIST => true, Frame::ITEM => true, Frame::DLIST => true,
        Frame::DESC => true, Frame::FOOTNOTE => true, Frame::DIV => true,
    ];

    /**
     * The leaves that hold only the lines indented past their marker (C2-B-234).
     *
     * @var array<int, bool>
     */
    private const LABELS = [Frame::HEADING => true, Frame::TERM => true, Frame::CAPTION => true];

    private string $source = '';

    public readonly Findings $findings;

    /**
     * @var array<int, \MarkupCarve\Carve\Block\Frame>
     */
    private array $stack = [];

    private ?Frame $leaf = null;

    private int $blank = 0;

    private int $i = 0;

    private int $col = 0;

    private int $base = 0;

    private int $le = 0;

    private int $ls = 0;

    private int $depth = 0;

    private ?Frame $pending = null;

    private ?Frame $closed = null;

    private ?Frame $closedParent = null;

    private int $markerAt = -1;

    private ?Marker $markerRead = null;

    private int $stripI = -1;

    private int $stripCol = 0;

    /**
     * Plus forms this parse recognized (C2-B-240 to C2-B-253).
     *
     * @var array<int, \MarkupCarve\Carve\Block\PlusEvent>
     */
    public array $plusEvents = [];

    private readonly ?ContentLines $contentLines;

    /**
     * @param \MarkupCarve\Carve\Block\Sink $sink
     */
    public function __construct(private Sink $sink)
    {
        $this->findings = $sink instanceof TreeSink ? $sink->findings : new Findings();
        $this->contentLines = $sink instanceof ContentLines ? $sink : null;
    }

    /**
     * @param string $source
     * @param bool $fileStart
     * @param int $depth The containers around the source that count toward the depth cap (C2-B-190).
     * @param bool $skipMark Whether a byte-order mark at the start is skipped; an included text comes without its own.
     *
     * @return \MarkupCarve\Carve\Block\Frame The document frame.
     */
    public function parse(string $source, bool $fileStart = true, int $depth = 0, bool $skipMark = true): Frame
    {
        $this->source = $source;
        $len = strlen($source);
        $doc = new Frame(Frame::DOCUMENT, 0);
        $this->stack = [$doc];
        $this->leaf = null;
        $this->pending = null;
        $this->closed = null;
        $this->closedParent = null;
        $this->blank = 0;
        $this->depth = $depth;
        $this->resetPlus();
        $this->sink->enter($doc, $doc);
        // C2-B-165: a byte-order mark is skipped before line 1 is read.
        $pos = $skipMark && str_starts_with($source, "\u{FEFF}") ? 3 : 0;
        $first = $fileStart;
        while ($pos < $len) {
            $nl = strpos($source, "\n", $pos);
            $next = $nl === false ? $len : $nl + 1;
            $end = $nl === false ? $len : $nl;
            // C2-B-010: a CR directly before LF is not part of the line.
            if ($nl !== false && $end > $pos && $source[$end - 1] === "\r") {
                $end--;
            }
            if ($first) {
                $first = false;
                if ($this->frontmatter($pos, $end)) {
                    $pos = $next;

                    continue;
                }
            }
            if (($this->plus !== null || $source[$pos] === '+') && $this->plusLine($pos, $end)) {
                $pos = $next;

                continue;
            }
            // feed() inlined: this runs once per line.
            if ($this->region !== null) {
                $this->regionLine($pos, $end);
            } elseif ($pos === $end && ($this->leaf === null || !isset(self::OPAQUE[$this->leaf->kind]))) {
                $this->emptyLine();
            } else {
                $this->line($pos, $end);
            }
            $pos = $next;
        }
        $this->plusAtEnd();
        $this->closeLeaf();
        $this->flushPending();
        $this->closeTo(0);
        $doc->end = $len;
        $this->sink->exit($doc);

        return $doc;
    }
}
