<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\NodeType;

/**
 * The report of a text with a line feed, and what it reads as without the feeds that start it.
 *
 * @internal
 */
final readonly class LineFeedLoss
{
    public function __construct(private State $w)
    {
    }

    /**
     * C2-W-117: outside a cell a line feed in text reads back as a soft break, so the value does not survive.
     *
     * @param string $value
     * @param \MarkupCarve\Carve\Writer\Context $c
     * @param int $next The byte behind the text, -1 for none.
     *
     * @return string The blank line in front of the text: the first text of a document that would open a block stands
     *   below one (C2-W-005).
     */
    public function report(string $value, Context $c, int $next): string
    {
        $opens = $value[0] === "\n" && $c->lineStart && $c->last === -1 && in_array($c->owner, ['top', 'quote', 'div'], true)
            && $this->opensBlockBare($value . ($next < 0 ? '' : chr($next)), $c->owner);
        $this->w->lose($c->textPath, 'text', $opens ? null : 'value');

        return $opens && $c->textPath === '/children/0/children/0' ? "\n" : '';
    }

    /**
     * C2-W-088: whether the bare text reads as another block, so that the node is lost. A table, a rule and a comment
     * lose the value alone, and a quote holds no definitions.
     */
    private function opensBlockBare(string $value, string $owner): bool
    {
        $type = ((new ReadbackParse())->tree($value . "\n")->children[0] ?? null)?->type();

        return match ($type) {
            null, NodeType::Paragraph, NodeType::Table, NodeType::ThematicBreak, NodeType::Comment => false,
            NodeType::Footnote, NodeType::LinkReferenceDefinition => $owner === 'top',
            default => true,
        };
    }
}
