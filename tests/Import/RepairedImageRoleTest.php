<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Import\HtmlImporter;
use MarkupCarve\Carve\Test\Support\ImportTree;
use PHPUnit\Framework\TestCase;

final class RepairedImageRoleTest extends TestCase
{
    public function testWrappedAltDoesNotBecomeBlockImageAfterReferenceRepair(): void
    {
        $html = '<p><img src="/o" alt="x' . "\n" . '%% y" data-carve-ref="r" data-carve-ref-shortcut></p>';
        $result = HtmlImporter::import($html);

        self::assertArrayNotHasKey('role', ImportTree::array($result)['children'][0]);
        self::assertSame('full', ImportTree::array($result)['children'][0]['children'][0]['refForm']);
        self::assertSame(
            ['import-carrier-ignored'],
            array_map(static fn ($entry): string => $entry->code->value, $result->diagnostics),
        );
    }

    public function testCaptionedImageRetainsItsRequiredRoleInsideAnotherCaption(): void
    {
        $html = '<figure><img src="outer" alt="o"><figcaption><img src="plain" alt="p">'
            . '<figure><img src="inner" alt="i"><figcaption>inner cap</figcaption></figure>'
            . '</figcaption></figure>';
        $result = HtmlImporter::import($html);

        $children = ImportTree::array($result)['children'][0]['caption']['children'];
        self::assertArrayNotHasKey('role', $children[0]);
        self::assertSame('image', $children[1]['role']);
    }
}
