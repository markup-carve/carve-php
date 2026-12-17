<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\ProseMirror;

use MarkupCarve\Carve\ProseMirror\ProseMirrorRenderer;
use MarkupCarve\Carve\ProseMirror\ProseMirrorToCarve;
use PHPUnit\Framework\TestCase;

final class EditorReferenceTargetsTest extends TestCase
{
    public function testRemovedAndRenamedTargets(): void
    {
        $renderer = new ProseMirrorRenderer();
        $save = new ProseMirrorToCarve();
        $doc = $renderer->renderSource("= Head\n\nx [Head][] y\n");
        array_shift($doc['content']);
        self::assertSame("x [Head](#Head) y\n", $save->convert($doc));

        $doc = $renderer->renderSource("{id=\"my id\"}\n= Head\n\nx [t][Head] y\n");
        $doc['content'][0]['content'][0]['text'] = 'New';
        self::assertSame("{id=\"my id\"}\n= New\n\nx [t](#my%20id) y\n", $save->convert($doc));

        $doc = $renderer->renderSource("x [t][r] y\n\n[r]: /u\n");
        array_pop($doc['content']);
        self::assertSame("x [t](/u) y\n", $save->convert($doc));
    }

    public function testDefinitionWinsAndGeneratedIdsFollowTheEdit(): void
    {
        $renderer = new ProseMirrorRenderer();
        $save = new ProseMirrorToCarve();
        $doc = $renderer->renderSource("= Head\n\nx [t][Head] y\n\n[Head]: /url\n");
        array_pop($doc['content']);
        self::assertSame("= Head\n\nx [t](/url) y\n", $save->convert($doc));

        $doc = $renderer->renderSource("{#Head}\n= Other\n\n= Head\n\n[Head][]\n");
        array_shift($doc['content']);
        $tree = $save->toTree($doc);
        self::assertSame('Head', $tree->children[0]->generatedId);
        self::assertSame('#Head', $tree->children[1]->children[0]->href);
    }

    public function testSurvivingHeadingAndEditedParagraph(): void
    {
        $doc = (new ProseMirrorRenderer())->renderSource("{#a}\n= Head\n\n{#b}\n= Head\n\nx [t][Head] y\n");
        $save = new ProseMirrorToCarve();
        array_shift($doc['content']);
        self::assertSame('#b', $save->toTree($doc)->children[1]->children[1]->href);
        $doc['content'][0]['attrs']['carve']['attrs']['id'] = 'c';
        self::assertSame('#c', $save->toTree($doc)->children[1]->children[1]->href);
        $doc['content'][1]['content'][0]['text'] = 'xz ';
        self::assertSame("{#c}\n= Head\n\nxz [t][Head] y\n", $save->convert($doc));
    }
}
