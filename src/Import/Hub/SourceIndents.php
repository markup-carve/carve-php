<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Event\DocumentPreParsedEvent;
use League\CommonMark\Input\MarkdownInputInterface;
use League\CommonMark\Parser\Block\BlockStart;
use League\CommonMark\Parser\Block\BlockStartParserInterface;
use League\CommonMark\Parser\Cursor;
use League\CommonMark\Parser\MarkdownParserStateInterface;

/**
 * Records the indent of each text line inside its containers, which league/commonmark drops before inline parsing.
 *
 * @internal
 */
final class SourceIndents implements BlockStartParserInterface, MarkdownInputInterface
{
    private ?MarkdownInputInterface $input = null;

    private int $line = 0;

    /**
     * @var array<int, array{string, int}> Line number => the indent and the column it starts at.
     */
    private array $indents = [];

    public function onDocumentPreParsed(DocumentPreParsedEvent $event): void
    {
        $this->input = $event->getMarkdown();
        $this->indents = [];
        $event->replaceMarkdown($this);
    }

    public function getContent(): string
    {
        return $this->input?->getContent() ?? '';
    }

    /**
     * @return iterable<int, string>
     */
    public function getLines(): iterable
    {
        foreach ($this->input?->getLines() ?? [] as $number => $line) {
            $this->line = $number;

            yield $number => $line;
        }
    }

    public function getLineCount(): int
    {
        return $this->input?->getLineCount() ?? 0;
    }

    /**
     * Never starts a block. The last call for a line comes after its containers are read.
     */
    public function tryStart(Cursor $cursor, MarkdownParserStateInterface $parserState): ?BlockStart
    {
        unset($this->indents[$this->line]);
        if ($cursor->getIndent() > 0) {
            $rest = $cursor->getRemainder();
            $this->indents[$this->line] = [substr($rest, 0, strspn($rest, " \t")), $cursor->getColumn()];
        }

        return BlockStart::none();
    }

    public function indent(int $line): string
    {
        return $this->indents[$line][0] ?? '';
    }

    /**
     * The indent of the line without up to `$width` columns; what is left of a partly removed tab is spaces.
     */
    public function dedented(int $line, int $width): string
    {
        [$indent, $column] = $this->indents[$line] ?? ['', 0];
        $removed = 0;
        $length = strlen($indent);
        for ($at = 0; $at < $length && $removed < $width; $at++) {
            $span = $indent[$at] === "\t" ? 4 - $column % 4 : 1;
            $column += $span;
            $removed += $span;
        }

        return str_repeat(' ', max(0, $removed - $width)) . substr($indent, $at);
    }

    /**
     * The columns the indent of the line spans.
     */
    public function width(int $line): int
    {
        [$indent, $start] = $this->indents[$line] ?? ['', 0];
        $column = $start;
        foreach (str_split($indent) as $char) {
            $column += $char === "\t" ? 4 - $column % 4 : strlen($char);
        }

        return $column - $start;
    }
}
