<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\ImportTree;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

/**
 * The 0.1 Rust assertion tests/markdown_import_commonmark_sweep.rs::a_loose_task_item_keeps_its_box.
 */
final class LooseGfmTaskPortTest extends TestCase
{
    public function testLooseGfmTaskItemsKeepTheirMarks(): void
    {
        $result = Carve::importDocument("* [ ] foo\n\n* [ ] bar\n", ...Opts::import(['from' => 'gfm']));

        self::assertSame("- [ ] foo\n\n- [ ] bar\n", $result->source);
        self::assertSame(' ', ImportTree::array($result)['children'][0]['children'][0]['task']['mark']);
        self::assertSame(' ', ImportTree::array($result)['children'][0]['children'][1]['task']['mark']);
    }
}
