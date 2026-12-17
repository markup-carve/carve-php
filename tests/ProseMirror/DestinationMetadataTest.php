<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\ProseMirror;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\ProseMirror\ProseMirrorRenderer;
use MarkupCarve\Carve\ProseMirror\ProseMirrorToCarve;
use PHPUnit\Framework\TestCase;

final class DestinationMetadataTest extends TestCase
{
    public function testHiddenAddressesAreSpelledOnSave(): void
    {
        $url = 'http://example.org/a b';
        $mark = ['type' => 'link', 'attrs' => ['href' => null, 'carve' => ['href' => $url]]];
        $text = ['type' => 'text', 'text' => 'x', 'marks' => [$mark]];
        $image = ['type' => 'image', 'attrs' => ['src' => null, 'alt' => 'y', 'carve' => ['src' => $url]]];
        $doc = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [$text, $image]]]];

        $this->assertSame("[x](http://example.org/a%20b)![y](http://example.org/a%20b)\n", (new ProseMirrorToCarve())->convert($doc));
    }

    public function testEditedDefinitionAddressWithAndWithoutDefinition(): void
    {
        $source = "[x][r]\n\n[r]: /two%20words\n";
        $doc = (new ProseMirrorRenderer())->render(Carve::parse($source));
        $text = $doc['content'][0]['content'][0];
        $doc['content'][0]['content'][0]['marks'][0]['attrs']['href'] = '/two words';
        $save = new ProseMirrorToCarve();
        $this->assertSame($source, $save->convert($doc));

        unset($doc['content'][1]);
        $doc['content'][0]['content'][] = $text;
        $this->assertSame("[xx](/two%20words)\n", $save->convert($doc));
    }
}
