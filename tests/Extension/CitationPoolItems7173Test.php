<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\Name;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#7173: a CSL pool from a configuration file is decoded JSON; an item that is no CSL item is skipped.
 */
final class CitationPoolItems7173Test extends TestCase
{
    public function testAPoolItemWithoutAnIdIsSkipped(): void
    {
        $bundle = Name::Citations->create([
            'bibliography' => [
                'not an item',
                3,
                null,
                (object)['id' => 'b', 'title' => 'An object.'],
                ['title' => 'No id.'],
                ['id' => 'a', 'author' => [['family' => 'Doe', 'given' => 'J.']], 'issued' => ['date-parts' => [[2020]]], 'title' => 'A'],
            ],
        ]);
        $result = Carve::renderWithDocumentTransforms(
            "See :cite[a].\n",
            $bundle->transforms(),
            ...Opts::render(['extensions' => [$bundle]]),
        );

        $this->assertStringContainsString('<li id="ref-a">Doe, J. (2020). A. <a href="#cite-a-1" class="ref-backref">', $result->html);
        $this->assertStringNotContainsString('No id.', $result->html);
        $this->assertStringNotContainsString('An object.', $result->html);
    }
}
