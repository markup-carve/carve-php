<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\ProseMirror;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\ProseMirror\PointerLog;
use MarkupCarve\Carve\ProseMirror\ProseMirrorToCarve;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#7230: a conversion holds the document once, so its peak stays near the typed tree it returns.
 */
final class ConversionMemoryTest extends TestCase
{
    public function testPeakStaysNearTheReturnedTree(): void
    {
        $doc = self::document(120);
        (new ProseMirrorToCarve())->toTree($doc);
        gc_collect_cycles();
        $base = memory_get_usage();
        memory_reset_peak_usage();
        $converter = new ProseMirrorToCarve();
        $tree = $converter->toTree($doc);
        $peak = memory_get_peak_usage() - $base;
        gc_collect_cycles();
        $retained = memory_get_usage() - $base;

        // Before the fix the peak was 2.5 times what the converter and its tree retain.
        $this->assertLessThan(2.2 * $retained, $peak);
        $this->assertSame('/content/0', $converter->pointerFor('/children/0'));
        $this->assertStringStartsWith('{', Carve::encodeTree($tree));
    }

    public function testThePointerLogKeepsOrderAndTheLastPairOfAPath(): void
    {
        $log = new PointerLog();
        $log->add('', '');
        $log->add('/children/0', '/content/0');
        $log->add("/metadata/fields/a\nb", '/content/1');
        $log->add('/children/0', '/content/2');

        $this->assertSame(['' => '', '/children/0' => '/content/2', "/metadata/fields/a\nb" => '/content/1'], $log->map());
    }

    public function testToTreeWithOriginsKeepsEveryPointer(): void
    {
        $doc = self::document(3);
        $converter = new ProseMirrorToCarve();
        $pointers = $converter->toTreeWithOrigins($doc)->pointers;
        $this->assertSame($pointers, $converter->savedTree($doc)['pointers']);
        $this->assertSame('/content/1/content/0/content/0/content/1/marks/0', $pointers['/children/1/children/0/children/0/children/1']);
        $paragraphText = '/children/1/children/0/children/0/children/0';
        $this->assertSame('/content/1/content/0/content/0/content/0', $converter->pointerFor($paragraphText));
    }

    /**
     * @return array<string, mixed>
     */
    private static function document(int $sections): array
    {
        $text = static fn (string $value, array $marks = []): array => ['type' => 'text', 'text' => $value]
            + ($marks === [] ? [] : ['marks' => $marks]);
        $paragraph = static fn (int $i): array => [

            'type' => 'paragraph',
            'content' => [
                $text("Paragraph $i, "),
                $text('bold', [['type' => 'bold']]),
                $text(' and a '),
                $text('link', [['type' => 'italic'], ['type' => 'link', 'attrs' => ['href' => "https://example.com/$i"]]]),
            ],
        ];
        $content = [];
        for ($i = 0; $i < $sections; $i++) {
            $content[] = ['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [$text("Section $i")]];
            $content[] = [

                'type' => 'bulletList',
                'content' => [
                    ['type' => 'listItem', 'content' => [$paragraph($i)]],
                    ['type' => 'listItem', 'content' => [$paragraph($i + 1)]],
                ],
            ];
            $content[] = [

                'type' => 'table',
                'content' => [
                    ['type' => 'tableRow', 'content' => [['type' => 'tableHeader', 'content' => [$paragraph($i)]]]],
                    ['type' => 'tableRow', 'content' => [['type' => 'tableCell', 'content' => [$paragraph($i)]]]],
                ],
            ];
        }

        return ['type' => 'doc', 'content' => $content];
    }
}
