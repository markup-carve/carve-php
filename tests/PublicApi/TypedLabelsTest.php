<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Extension\ClaimName;
use MarkupCarve\Carve\Extension\CodeGroup;
use MarkupCarve\Carve\Extension\Details;
use MarkupCarve\Carve\Extension\Spoiler;
use MarkupCarve\Carve\Option\Labels;
use MarkupCarve\Carve\OptionErrorReason;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

/**
 * `Labels` types the 15 core labels; extension labels are qualified (carve#8042 F3).
 */
final class TypedLabelsTest extends TestCase
{
    public function testCoreLabelsAreNamedProperties(): void
    {
        $html = Carve::render(
            "::: code-group\n```php [A]\nx\n```\n:::\n",
            new Options(extensions: [CodeGroup::bundle()], labels: new Labels(codeGroup: 'Beispiele')),
        );
        self::assertStringContainsString('Beispiele', $html);
        self::assertStringNotContainsString('Code examples', $html);
    }

    public function testExtensionLabelsUseTheirQualifiedName(): void
    {
        $labels = new Labels(extensions: [ClaimName::DETAILS => 'Mehr', ClaimName::SPOILER_BLOCK => 'Geheim']);
        $options = new Options(extensions: [Details::bundle(), Spoiler::bundle()], labels: $labels);
        self::assertStringContainsString('Mehr', Carve::render("::: details\nBody\n:::\n", $options));
        self::assertStringContainsString('Geheim', Carve::render("::: spoiler\nBody\n:::\n", $options));
    }

    public function testAnUnqualifiedExtensionKeyIsRefused(): void
    {
        try {
            new Labels(extensions: ['details' => 'Mehr']);
            self::fail('expected a refusal');
        } catch (CarveOptionError $error) {
            self::assertSame('/labels/details', $error->path);
            self::assertSame(OptionErrorReason::InvalidValue, $error->reason);
            self::assertSame('option labels: unknown label details', $error->getMessage());
        }
    }

    public function testAMisspelledCoreKeyInAnOptionArrayIsRefused(): void
    {
        $this->expectException(CarveOptionError::class);
        Carve::render("a\n", ...Opts::render(['labels' => ['footnoteBacklinnk' => 'Back']]));
    }
}
