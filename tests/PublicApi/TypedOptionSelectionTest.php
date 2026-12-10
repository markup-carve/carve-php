<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Generated\Option\RenderProfile;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Generated\OptionsConverter;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\OptionErrorReason;
use PHPUnit\Framework\TestCase;
use ReflectionParameter;

final class TypedOptionSelectionTest extends TestCase
{
    public function testAnOmittedOptionIsNotValidatedAsAnExplicitOption(): void
    {
        self::assertSame('full', (new OptionsConverter(new Options()))->toInternalFor(['parse'])->profile->value);
    }

    public function testAnExplicitDefaultValueStillRequiresItsOperation(): void
    {
        try {
            (new OptionsConverter(new Options(profile: RenderProfile::Full)))->toInternalFor(['parse']);
            self::fail('a render option must be refused by parse');
        } catch (CarveOptionError $error) {
            self::assertSame('/profile', $error->path);
            self::assertSame(['profile', OptionErrorReason::UnreadOption], [$error->option, $error->reason]);
            self::assertSame('option profile: not read by this call', $error->getMessage());
        }
    }

    public function testAWithEditRetainsEarlierExplicitSelections(): void
    {
        $options = (new Options(profile: RenderProfile::Full))->withHeadingShift(0);
        try {
            (new OptionsConverter($options))->toInternalFor(['parse']);
            self::fail('the earlier render option must remain selected');
        } catch (CarveOptionError $error) {
            self::assertSame('/headingShift', $error->path);
        }
        self::assertSame(0, (new OptionsConverter($options))->toInternalFor(['render'])->headingShift);
    }

    public function testHtmlImportDoesNotDropAnUnrelatedExplicitOption(): void
    {
        try {
            (new OptionsConverter(new Options(maxNodes: 25, profile: RenderProfile::Full)))->toHtmlImportArray();
            self::fail('a render option must be refused by HTML import');
        } catch (CarveOptionError $error) {
            self::assertSame('/profile', $error->path);
        }
    }

    public function testLabelsRenderersAndUrlPolicyTakeNoNull(): void
    {
        foreach (['labels', 'renderers', 'urlPolicy'] as $name) {
            $type = (new ReflectionParameter([Options::class, '__construct'], $name))->getType();
            self::assertNotNull($type);
            self::assertFalse($type->allowsNull(), $name);
        }
    }

    public function testEveryPinnedOptionTracksAnExplicitDefaultSelection(): void
    {
        $defaults = new Options();
        foreach (array_keys(Tables::OPTIONS) as $name) {
            $value = $name === 'maxNodes' ? 1 : $defaults->{$name};
            $options = new Options(...[$name => $value]);
            try {
                (new OptionsConverter($options))->toInternalFor(['unread-stage']);
                self::fail('option ' . $name . ' was discarded');
            } catch (CarveOptionError $error) {
                self::assertSame('/' . $name, $error->path);
            }
        }
    }
}
