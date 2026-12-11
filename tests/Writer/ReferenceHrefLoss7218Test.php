<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Writer\CarveWriteError;
use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\TestCase;

final class ReferenceHrefLoss7218Test extends TestCase
{
    public function testTicketTreeReportsTheSuppliedHrefWithoutPositions(): void
    {
        $tree = [
            'type' => 'document',
            'astVersion' => '3.0',
            'srcByteLength' => 0,
            'children' => [
                [

                    'type' => 'paragraph',
                    'children' => [
                        [
                            'type' => 'link',
                            'href' => '/b',
                            'key' => 'x',
                            'namespace' => 'link',
                            'refForm' => 'full',
                            'children' => [['type' => 'text', 'value' => 't']],
                        ],
                    ],
                ],
                ['type' => 'link_reference_definition', 'key' => 'x', 'namespace' => 'link', 'href' => '/a'],
            ],
        ];
        $written = Writer::writeWithDiagnostics($tree);

        self::assertSame("[t][x]\n\n[x]: /a\n", $written->source);
        self::assertSame([['field-unspellable', '/children/0/children/0/href']], self::entries($written->diagnostics));
    }

    public function testDecodedLinkPositionSurvivesHrefLoss(): void
    {
        $tree = self::tree("[t][x]\n\n[x]: /a\n");
        $tree['children'][0]['children'][0]['href'] = '/b';
        $tree['children'][0]['children'][0]['pos'] = [
            'startLine' => 1,
            'endLine' => 1,
            'startColumn' => 4,
            'endColumn' => 10,
            'startOffset' => 3,
            'endOffset' => 9,
        ];

        $losses = array_values(array_filter(
            Writer::writeWithDiagnostics($tree)->diagnostics,
            static fn ($entry): bool => $entry->path === '/children/0/children/0/href',
        ));
        self::assertCount(1, $losses);
        self::assertSame([3, 9], [$losses[0]->range?->startOffset, $losses[0]->range?->endOffset]);
    }

    public function testFirstDefinitionWinsAndSourceOnlyWriteRefuses(): void
    {
        $tree = self::tree('[t][x]' . "\n\n" . '[x]: /a' . "\n" . '[x]: /b' . "\n");
        $tree['children'][0]['children'][0]['href'] = '/b';
        $written = Writer::writeWithDiagnostics($tree);

        self::assertSame("[t][x]\n\n[x]: /a\n\n[x]: /b\n", $written->source);
        self::assertSame([['field-unspellable', '/children/0/children/0/href']], self::entries($written->diagnostics));
        $this->expectException(CarveWriteError::class);
        Writer::write($tree);
    }

    public function testUnresolvedAndSiblingReferencesReportTheirOwnPaths(): void
    {
        $tree = self::tree('[a][x] [b][x]' . "\n");
        $tree['children'][0]['children'][0]['href'] = '/b';
        $tree['children'][0]['children'][2]['href'] = '/b';

        self::assertSame([
            ['field-unspellable', '/children/0/children/0/href'],
            ['field-unspellable', '/children/0/children/2/href'],
        ], self::entries(Writer::writeWithDiagnostics($tree)->diagnostics));
    }

    public function testAHeadingReferenceChecksTheWrittenTarget(): void
    {
        $tree = self::tree("# Heading\n\n[t][Heading]\n");
        self::assertSame([], Writer::writeWithDiagnostics($tree)->diagnostics);
        $tree['children'][1]['children'][0]['href'] = '/other';

        self::assertSame([
            ['field-unspellable', '/children/1/children/0/href'],
        ], self::entries(Writer::writeWithDiagnostics($tree)->diagnostics));
    }

    public function testStaleHeadingIdDoesNotHideTheWrittenTarget(): void
    {
        $tree = self::tree("# Old\n\n[t][Old]\n");
        $tree['children'][0]['children'][0]['value'] = 'New';
        $tree['children'][1]['children'][0]['key'] = 'New';

        self::assertSame([
            ['field-unspellable', '/children/1/children/0/href'],
        ], self::entries(Writer::writeWithDiagnostics($tree)->diagnostics));
    }

    public function testExternalDefinitionKeysKeepFragmentContext(): void
    {
        $tree = self::tree("[t][x]\n\n[x]: /a\n");
        array_pop($tree['children']);
        $written = Writer::writeWithDiagnostics($tree, options: ['linkKeys' => ['x' => true]]);

        self::assertSame([], $written->diagnostics);
    }

    public function testUnusedFootnoteHeadingCannotKeepASuppliedHref(): void
    {
        $source = "[t][Hidden]\n\n[^n]: {#h}\n  = Hidden\n";
        $tree = self::tree($source);
        $tree['children'][0]['children'][0]['href'] = '#h';

        $written = Writer::writeWithDiagnostics($tree);
        self::assertSame($source, $written->source);
        self::assertSame([
            ['field-unspellable', '/children/0/children/0/href'],
        ], self::entries($written->diagnostics));
        self::assertNull(self::firstLinkHref(self::tree($written->source)));
        $this->expectException(CarveWriteError::class);
        Writer::write($tree);
    }

    public function testBodyHeadingPrecedesAUsedFootnoteHeading(): void
    {
        $source = "[t][Hidden] [^n]\n\n[^n]: {#note}\n  = Hidden\n\n{#body}\n= Hidden\n";
        $tree = self::tree($source);
        self::assertSame('#body', self::firstLinkHref($tree));
        self::assertSame([], Writer::writeWithDiagnostics($tree)->diagnostics);
        $tree['children'][0]['children'][0]['href'] = '#note';
        self::assertSame([
            ['field-unspellable', '/children/0/children/0/href'],
        ], self::entries(Writer::writeWithDiagnostics($tree)->diagnostics));
    }

    public function testNestedUsedFootnoteHeadingIsVisibleOnlyWhenReached(): void
    {
        $active = self::tree("[t][Hidden] [^outer]\n\n[^outer]: [^inner]\n[^inner]: {#h}\n  = Hidden\n");
        self::assertSame('#h', self::firstLinkHref($active));
        self::assertSame([], Writer::writeWithDiagnostics($active)->diagnostics);

        $inactive = self::tree("[t][Hidden]\n\n[^outer]: [^inner]\n[^inner]: {#h}\n  = Hidden\n");
        $inactive['children'][0]['children'][0]['href'] = '#h';
        self::assertSame([
            ['field-unspellable', '/children/0/children/0/href'],
        ], self::entries(Writer::writeWithDiagnostics($inactive)->diagnostics));
    }

    public function testBodyNotePrecedesCaptionNoteForAHeadingReference(): void
    {
        $source = "[t][Hidden]\n\n> x [^b]\n^ cap [^a]\n\n[^a]: {#a}\n  = Hidden\n\n[^b]: {#b}\n  = Hidden\n";
        $tree = self::tree($source);
        self::assertSame('#b', self::firstLinkHref($tree));
        $written = Writer::writeWithDiagnostics($tree);
        self::assertSame($source, $written->source);
        self::assertSame([], $written->diagnostics);

        $tree['children'][0]['children'][0]['href'] = '#a';
        self::assertSame([
            ['field-unspellable', '/children/0/children/0/href'],
        ], self::entries(Writer::writeWithDiagnostics($tree)->diagnostics));
    }

    public function testOneThousandBodyAndCaptionNoteMixesMatchReadback(): void
    {
        for ($variant = 0; $variant < 1000; $variant++) {
            $label = 'Hidden' . $variant;
            $body = (int)floor($variant / 4) % 2 === 0 ? 'b' : 'a';
            $caption = $body === 'b' ? 'a' : 'b';
            $host = match ($variant % 4) {
                0 => "> x [^{$body}]\n^ cap [^{$caption}]",
                1 => "> x [^{$body}]\n> y [^{$body}]\n^ cap [^{$caption}]",
                2 => "| x [^{$body}] |\n^ cap [^{$caption}]",
                default => "| x [^{$body}] |\n| y [^{$body}] |\n^ cap [^{$caption}]",
            };
            $source = "[t][{$label}]\n\n{$host}\n\n[^a]: {#a}\n  = {$label}\n[^b]: {#b}\n  = {$label}\n";
            $tree = self::tree($source);
            self::assertSame('#' . $body, self::firstLinkHref($tree), 'Variant ' . $variant);
            $written = Writer::writeWithDiagnostics($tree);
            self::assertSame([], $written->diagnostics, 'Variant ' . $variant);
            self::assertSame(self::firstLinkHref($tree), self::firstLinkHref(self::tree($written->source)), 'Variant ' . $variant);
        }
    }

    public function testOneThousandHeadingAndNoteVariantsMatchReadback(): void
    {
        for ($variant = 0; $variant < 1000; $variant++) {
            $label = 'Hidden' . (int)(floor($variant / 10) % 20);
            $id = 'note' . ($variant % 10);
            $source = self::variantSource((int)floor($variant / 200), $label, $id);
            $tree = self::tree($source);
            $path = $variant < 800 ? '/children/0/children/0/href' : '/children/0/children/0/children/0/href';
            if ($variant < 800) {
                $link = &$tree['children'][0]['children'][0];
            } else {
                $link = &$tree['children'][0]['children'][0]['children'][0];
            }
            $link['href'] = $variant % 2 === 0 ? '#' . $id : '#other';
            $written = Writer::writeWithDiagnostics($tree);
            $readback = self::firstLinkHref(self::tree($written->source));
            $loss = in_array(['field-unspellable', $path], self::entries($written->diagnostics), true);
            self::assertSame($link['href'] !== $readback, $loss, 'Variant ' . $variant);
            unset($link);
        }
    }

    private static function variantSource(int $shape, string $label, string $id): string
    {
        $note = "[^n]: {#{$id}}\n  = {$label}\n";
        $body = "\n{#body}\n= {$label}\n";

        return match ($shape) {
            0 => "[t][{$label}]\n\n" . $note,
            1 => "[t][{$label}] [^n]\n\n" . $note,
            2 => "[t][{$label}]\n\n" . $note . $body,
            3 => "[t][{$label}] [^n]\n\n" . $note . $body,
            default => "> [t][{$label}]\n\n" . $note,
        };
    }

    /**
     * @param array<mixed> $tree
     */
    private static function firstLinkHref(array $tree): ?string
    {
        if (($tree['type'] ?? null) === 'link') {
            return is_string($tree['href'] ?? null) ? $tree['href'] : null;
        }
        foreach ($tree['children'] ?? [] as $child) {
            if (is_array($child)) {
                $href = self::firstLinkHref($child);
                if ($href !== null) {
                    return $href;
                }
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private static function tree(string $source): array
    {
        $tree = json_decode(Carve::encodeTree(Carve::parse($source)), true);
        self::assertIsArray($tree);

        return $tree;
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return list<array{string, string|null}>
     */
    private static function entries(array $diagnostics): array
    {
        return array_map(static fn ($entry): array => [$entry->code->value, $entry->path], $diagnostics);
    }
}
