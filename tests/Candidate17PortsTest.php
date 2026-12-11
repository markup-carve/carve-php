<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\ListTable;
use MarkupCarve\Carve\Include\ArrayFileResolver;
use MarkupCarve\Carve\Test\Support\ImportTree;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class Candidate17PortsTest extends TestCase
{
    public function testListTableMergesAuthoredStyleAndAlignment(): void
    {
        $source = "::: list-table\n- -{style=\"color: red;\" align=right} a\n:::";
        $html = Carve::render($source, ...Opts::render(['extensions' => [ListTable::bundle()]]));

        self::assertStringContainsString('<td style="color: red; text-align: right;">a</td>', $html);
        self::assertSame(1, substr_count($html, ' style='));
    }

    public function testHtmlImportReadsLabelsForGeneratedAdmonitionName(): void
    {
        $html = '<aside class="admonition note" aria-label="Hinweis"><p>Text.</p></aside>';
        $document = ImportTree::array(Carve::importDocument($html, Opts::of(['labels' => ['admonitionNote' => 'Hinweis']])));

        self::assertArrayNotHasKey('attrs', $document['children'][0]);
        $different = ImportTree::array(Carve::importDocument($html, Opts::of(['labels' => ['admonitionNote' => 'Note']])));
        self::assertSame([['aria-label', 'Hinweis']], $different['children'][0]['attrs']['keyValues']);
    }

    public function testFileResolverAllowsContainedAbsolutePathsByDefault(): void
    {
        $path = '/var/tmp/phprul1-candidate17-missing.crv';
        $default = ArrayFileResolver::closure('/var/tmp');
        $restricted = ArrayFileResolver::closure('/var/tmp', false);

        self::assertSame(['error' => 'not-found'], $default(['path' => $path]));
        self::assertSame(['error' => 'outside-root'], $restricted(['path' => $path]));
    }
}
