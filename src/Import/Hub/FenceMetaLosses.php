<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use MarkupCarve\Carve\Diagnostics\ByteRange;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Confidence;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\Fidelity;
use MarkupCarve\Carve\Diagnostics\RecordCode;
use MarkupCarve\Carve\Diagnostics\Severity;
use MarkupCarve\Carve\LineOptions\FenceLineOptionsParser;

/**
 * carve#7851: the info string after a fence's language does not reach the tree, so each one is reported.
 *
 * @internal
 */
final class FenceMetaLosses
{
    /**
     * @param \MarkupCarve\Carve\Import\Hub\Sink $sink Receives the input line of each fence whose info holds more than the language.
     * @param int $lineBase The input lines before the parsed body (the frontmatter).
     * @param array<int>|null $bodyLines Per parsed line, its 1-based line in the body, where a fold joined lines.
     */
    public function __construct(private Sink $sink, private int $lineBase = 0, private ?array $bodyLines = null)
    {
    }

    public function onDocumentParsed(DocumentParsedEvent $event): void
    {
        foreach ($event->getDocument()->iterator() as $node) {
            if (
                $node instanceof FencedCode && preg_match('/[ \t]/', trim((string)$node->getInfo())) === 1
                && (new FenceLineOptionsParser())->fromInfo((string)$node->getInfo()) === null
            ) {
                $line = (int)$node->getStartLine();
                $this->sink->fenceMetaLines[] = $this->lineBase + ($this->bodyLines[$line - 1] ?? $line);
            }
        }
    }

    /**
     * One loss per recorded fence line of `$input`, ranged over its meta where the line spells one.
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function losses(string $input): array
    {
        $lines = $this->sink->fenceMetaLines;
        if ($lines === []) {
            return [];
        }
        $lines = array_unique($lines);
        sort($lines);
        preg_match_all('/\r\n?|\n/', $input, $breaks, PREG_OFFSET_CAPTURE);
        $starts = [0];
        foreach ($breaks[0] as [$break, $at]) {
            $starts[] = $at + strlen($break);
        }
        $out = [];
        foreach ($lines as $line) {
            $start = $starts[$line - 1] ?? null;
            if ($start === null) {
                continue;
            }
            $end = $starts[$line] ?? strlen($input);
            $span = $this->metaSpan(rtrim(substr($input, $start, $end - $start), "\r\n"));
            // The library splits the info string after decoding it; a meta behind an entity such as `&#32;` has no
            // span of its own.
            $range = $span === null ? null : new ByteRange($start + $span[0], $start + $span[1]);
            $out[] = $this->loss($range, $line);
        }

        return $out;
    }

    /**
     * The byte span of the text after the language; container markers hold no backtick or tilde.
     *
     * @return array{int, int}|null
     */
    private function metaSpan(string $line): ?array
    {
        if (preg_match('/[`~]/', $line, $fence, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }
        if (preg_match('/\G(?:`+|~+)[ \t]*[^ \t]+[ \t]+(?=[^ \t])/', $line, $head, 0, $fence[0][1]) !== 1) {
            return null;
        }
        $from = $fence[0][1] + strlen($head[0]);

        return [$from, strlen(rtrim($line, " \t"))];
    }

    private function loss(?ByteRange $range, int $line): Diagnostic
    {
        return new Diagnostic(
            new RecordCode('import-attribute-dropped'),
            Severity::Warning,
            Channel::RenderLoss,
            'Code fence info after the language dropped',
            range: $range,
            foreignType: 'codeFencedFenceMeta',
            sourceLine: $line,
            fidelity: Fidelity::Dropped,
            confidence: Confidence::Exact,
        );
    }
}
