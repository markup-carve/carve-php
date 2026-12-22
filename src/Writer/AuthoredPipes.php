<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Diagnostics\DiagnosticCode;
use MarkupCarve\Carve\Lint\Linter;

/**
 * C2-W-146 in text written as authored: a leading pipe that `table-shaped-paragraph` reports takes a backslash.
 * Every other mark stays as authored, and so does the text of a reference (C2-W-075).
 *
 * @internal
 */
final class AuthoredPipes
{
    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const LEAVES = [NodeType::Paragraph, NodeType::Heading, NodeType::DefinitionTerm, NodeType::CellParagraph];

    public function __construct(private readonly NodeRead $nodeRead)
    {
    }

    /**
     * The source with the escapes, or null where no leaf needs one.
     *
     * @param string $source
     * @param \MarkupCarve\Carve\Ast\Node\Document $read The read of `$source`, with offsets.
     * @param array<\MarkupCarve\Carve\Ast\Node> $leaves The blocks of `$read` that stand as authored.
     */
    public function escaped(string $source, Document $read, array $leaves): ?string
    {
        $pipes = [];
        foreach ((new Linter())->writerFindings($source, $read) as $finding) {
            if ($finding->knownCode() === DiagnosticCode::TableShapedParagraph && $finding->range !== null) {
                $pipes[] = $finding->range->startOffset;
            }
        }
        if ($pipes === []) {
            return null;
        }
        sort($pipes);
        $texts = $this->texts($leaves);
        $written = '';
        $from = 0;
        $text = 0;
        foreach ($pipes as $at) {
            while (isset($texts[$text]) && $texts[$text][1] <= $at) {
                $text++;
            }
            if (isset($texts[$text]) && $texts[$text][0] <= $at) {
                $written .= substr($source, $from, $at - $from) . '\\';
                $from = $at;
            }
        }

        return $written === '' ? null : $written . substr($source, $from);
    }

    /**
     * The byte spans, in order, of the text in `$leaves` that is no part of a reference.
     *
     * @param array<\MarkupCarve\Carve\Ast\Node> $leaves
     *
     * @return array<array{int, int}>
     */
    private function texts(array $leaves): array
    {
        $spans = [];
        $pending = array_filter($leaves, fn (Node $leaf): bool => $this->nodeRead->isAny($leaf, self::LEAVES));
        while (($node = array_pop($pending)) !== null) {
            if ($this->nodeRead->isAny($node, [NodeType::Link, NodeType::Image]) && $this->nodeRead->has($node, 'refForm')) {
                continue;
            }
            if ($this->nodeRead->is($node, NodeType::Text)) {
                $pos = $this->nodeRead->pos($node);
                if ($pos !== null) {
                    $spans[] = [$pos->startOffset, $pos->endOffset];
                }
            }
            array_push($pending, ...$this->nodeRead->childList($node));
        }

        sort($spans);

        return $spans;
    }
}
