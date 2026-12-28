<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Import\HtmlNode;
use MarkupCarve\Carve\Import\SourceAnchorMatches;
use MarkupCarve\Carve\Option\Adapter;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * An adapter drops nodes and creates new ones, and PHP gives a new node the object id of a dropped one.
 */
final class SourceRangeIdentityTest extends TestCase
{
    public function testANewNodeHasNoOriginOfADroppedOne(): void
    {
        $matches = new SourceAnchorMatches();
        $dropped = new HtmlNode(HtmlNode::ELEMENT, 'strong');
        $matches->noteOrigin($dropped, 1, 2);
        $this->assertSame(1, $matches->cloneStart($dropped, 7));

        $id = spl_object_id($dropped);
        unset($dropped);
        $fresh = new HtmlNode(HtmlNode::ELEMENT, 'em');

        $this->assertSame($id, spl_object_id($fresh), 'the new node does not take the id of the dropped one');
        $this->assertSame(7, $matches->cloneStart($fresh, 7));
    }

    public function testACreatedElementDoesNotReportTheRangeOfADroppedOne(): void
    {
        $html = '<b><span style="font-style:italic"><ul>y <blockquote><b><h2><strong><blockquote></strong>';
        $options = new Options(adapter: Adapter::GoogleDocs);
        $held = [];
        // Each held object moves the ids that the import frees and takes again.
        for ($shift = 0; $shift < 64; $shift++) {
            $ranges = [];
            foreach (Carve::importDocument($html, $options)->diagnostics as $diagnostic) {
                $range = $diagnostic->range;
                $ranges[] = $diagnostic->foreignType . ' ' . $range?->startOffset . '-' . $range?->endOffset;
            }
            $this->assertSame(['strong 39-41', 'blockquote 41-89', 'ul 35-89'], $ranges, 'with ' . count($held) . ' objects held');
            $held[] = new stdClass();
        }
    }
}
