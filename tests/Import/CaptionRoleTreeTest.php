<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Import\HtmlImporter;
use MarkupCarve\Carve\Json\TypedTree;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6658 stage I1: the writer reads a caption paragraph's role, the returned tree drops it, and one tree is
 * built for both.
 */
final class CaptionRoleTreeTest extends TestCase
{
    /**
     * @return array<string, array{string, string, array<string>, string}>
     */
    public static function imports(): array
    {
        return [
            'an image caption' => [
                '<figure><img src="a.png" alt="A"><figcaption><img src="b.png" alt="B"></figcaption></figure>',
                "![A](a.png)\n^ ![B](b.png)\n",
                [],
                '{"type":"document","children":[{"type":"paragraph","children":[{"type":"image","src":"a.png","alt":"A"}],'
                . '"caption":{"type":"caption","children":[{"type":"paragraph","children":[{"type":"image","src":"b.png",'
                . '"alt":"B"}]}]},"role":"image"}],"astVersion":"3.0"}',
            ],
            'a captioned figure in a caption' => [
                '<figure><img src="a.png" alt="A"><figcaption><figure><img src="x.png" alt="X">'
                . '<figcaption><img src="y.png" alt="Y"></figcaption></figure></figcaption></figure>',
                "![A](a.png)\n^ ![X](x.png) ![Y](y.png)\n",
                [
                    'field-unspellable /children/0/caption/children/0/role',
                    'structure-unspellable /children/0/caption/children/0/caption',
                    'structure-unspellable /children/0/caption/children/0/caption/children/0',
                ],
                '{"type":"document","children":[{"type":"paragraph","children":[{"type":"image","src":"a.png","alt":"A"}],'
                . '"caption":{"type":"caption","children":[{"type":"paragraph","children":[{"type":"image","src":"x.png",'
                . '"alt":"X"}],"caption":{"type":"caption","children":[{"type":"paragraph","children":[{"type":"image",'
                . '"src":"y.png","alt":"Y"}]}]},"role":"image"}]},"role":"image"}],"astVersion":"3.0"}',
            ],
        ];
    }

    /**
     * @param string $html
     * @param string $source
     * @param array<string> $losses
     * @param string $tree
     */
    #[DataProvider('imports')]
    public function testTheTreeDropsTheRolesTheWriterRead(string $html, string $source, array $losses, string $tree): void
    {
        $result = HtmlImporter::import($html);

        $this->assertSame($source, $result->source);
        $this->assertSame($losses, array_map(static fn (Diagnostic $d): string => $d->code->value . ' ' . $d->path, $result->diagnostics));
        $this->assertSame($tree, TypedTree::json($result->tree));
    }
}
