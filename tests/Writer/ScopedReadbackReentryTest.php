<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Enum\InlineExtensionForm;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Writer\ReadbackRound;
use PHPUnit\Framework\TestCase;

final class ScopedReadbackReentryTest extends TestCase
{
    public function testExtensionParseDoesNotInheritGroupReferenceScope(): void
    {
        $nested = [];
        $extension = new ExtensionDefinition(
            'review.example',
            '1',
            matcher: new Matcher(InlineExtensionForm::Inline, 'example'),
            transform: static function (Claim $claim) use (&$nested): null {
                $tree = Carve::parse('[key]');
                $nested[] = $tree->children[0]->children[0]->type()->value;

                return null;
            },
        );

        Carve::parse(':example[x]', Opts::of(['extensions' => [$extension]]));
        ReadbackRound::read(':example[x]', [
            'extensions' => [$extension],
            'scope' => ['linkKeys' => ['key' => true]],
        ]);

        $this->assertSame(['text', 'text'], $nested);
    }
}
