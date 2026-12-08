<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Corpus;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class LossFieldPathTest extends TestCase
{
    public function testSuppliedFallbackLinkNamesHrefField(): void
    {
        foreach (Corpus::clauseCases() as $case) {
            if (($case['id'] ?? null) !== 'CC-459') {
                continue;
            }
            $tree = Carve::decodeTree(json_encode($case['tree'], JSON_THROW_ON_ERROR));
            $result = Carve::renderWithDiagnostics(Opts::doc($tree));
            self::assertSame('<p><a href="">a</a></p>', $result->html);
            self::assertSame('/children/0/fallback/0/children/0/href', $result->diagnostics[1]->path);

            return;
        }
        self::fail('CC-459 is not pinned');
    }

    public function testSuppliedImageNamesSrcField(): void
    {
        $tree = Carve::decodeTree(Carve::encodeTree(Carve::parse('![a](javascript:x)')));
        $result = Carve::renderWithDiagnostics(Opts::doc($tree));
        self::assertSame('/children/0/children/0/src', $result->diagnostics[0]->path);
        self::assertSame('Blanked a denied image source', $result->diagnostics[0]->message);
    }

    public function testSourceLossNamesHrefField(): void
    {
        // CC-3338 (carve#7791): a source render names the field too.
        $result = Carve::renderWithDiagnostics('[a](javascript:x)');
        self::assertSame('/children/0/children/0/href', $result->diagnostics[0]->path);
    }

    public function testGeneratedSocialDestinationHasNoField(): void
    {
        $tree = Carve::decodeTree(Carve::encodeTree(Carve::parse('@alice')));
        $result = Carve::renderWithDiagnostics(Opts::doc($tree), ...Opts::render(['social' => ['mentionUrl' => 'javascript:{name}']]));
        self::assertSame('/children/0/children/0', $result->diagnostics[0]->path);
    }
}
