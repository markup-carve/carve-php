<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Enum\InlineExtensionForm;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Extension\Spoiler;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;
use stdClass;
use WeakReference;

final class ExtensionCallbackRepairTest extends TestCase
{
    public function testRepairAcceptsAnExtensionWithCallbacks(): void
    {
        $source = "  e\\]*{.c}}\\[f](x)[][k\\\\[] l](x){.c}[a\n  e\\]*}\\[f](x)[k\\\\[] l](x){.c}[a\n\n[x]: /u";

        $result = Carve::formatWithDiagnostics($source, Opts::of(['extensions' => [Spoiler::bundle()]]));

        $this->assertSame([], $result->diagnostics);
        $this->assertSame($result->source, Carve::format($result->source, Opts::of(['extensions' => [Spoiler::bundle()]])));
    }

    public function testRepairReleasesCallbackCapturesAfterTheWrite(): void
    {
        $source = "  e\\]*{.c}}\\[f](x)[][k\\\\[] l](x){.c}[a\n  e\\]*}\\[f](x)[k\\\\[] l](x){.c}[a\n\n[x]: /u";
        $owner = new stdClass();
        $weak = WeakReference::create($owner);
        $extension = new ExtensionDefinition(
            'review.example',
            '1',
            matcher: new Matcher(InlineExtensionForm::Inline, 'review'),
            transform: static function (Claim $claim) use ($owner): null {
                return null;
            },
        );

        Carve::formatWithDiagnostics($source, Opts::of(['extensions' => [Spoiler::bundle(), $extension]]));
        unset($owner, $extension);
        gc_collect_cycles();

        $this->assertNull($weak->get());
    }
}
