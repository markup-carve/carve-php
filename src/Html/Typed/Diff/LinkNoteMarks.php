<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed\Diff;

/**
 * C2-H-088: the note marks of a changed link in source order, written behind its `</a>`. A node of its text renders
 * inside a carrier link, so it writes no anchor of its own (C2-H-081).
 *
 * @internal
 */
final class LinkNoteMarks
{
    /**
     * @var string The destination of the carrier link.
     */
    public const HREF = '#';

    /**
     * @var string Each mark ends so (C2-H-088).
     */
    private const MARK_END = '</sup></a>';

    private string $out = '';

    private string $removed = '';

    private string $added = '';

    public function __construct(private readonly DiffMarkup $markup)
    {
    }

    /**
     * The text and the marks of a rendered carrier link.
     */
    public function split(string $carrier): InlineHtml
    {
        $end = $length = strlen($carrier);
        $close = strlen(self::MARK_END);
        while (substr($carrier, $end - $close, $close) === self::MARK_END) {
            // A negative offset is where the search to the left begins.
            $start = strrpos($carrier, '<a ', $end - $length - $close);
            if ($start === false || $start === 0 || !str_contains(substr($carrier, $start, $end - $start), ' role="doc-noteref"')) {
                break;
            }
            $end = $start;
        }
        $text = (int)strpos($carrier, '>') + 1;

        return new InlineHtml(substr($carrier, $text, $end - strlen('</a>') - $text), substr($carrier, $end));
    }

    /**
     * C2-H-221: between two retained marks, one run of deletions, then one of insertions.
     */
    public function add(DiffStepKind $kind, string $html): void
    {
        if ($html === '') {
            return;
        }
        if ($kind === DiffStepKind::Old) {
            $this->removed .= $html;
        } elseif ($kind === DiffStepKind::New) {
            $this->added .= $html;
        } else {
            $this->out .= $this->edits() . $html;
            $this->removed = $this->added = '';
        }
    }

    public function html(): string
    {
        return $this->out . $this->edits();
    }

    private function edits(): string
    {
        return $this->markup->mark(DiffStepKind::Old, $this->removed) . $this->markup->mark(DiffStepKind::New, $this->added);
    }
}
