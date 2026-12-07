<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\Generated\Option\RenderProfile;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\OptionError;
use PHPUnit\Framework\TestCase;

final class TypedOptionSelectionTest extends TestCase
{
    public function testAnOmittedOptionIsNotValidatedAsAnExplicitOption(): void
    {
        self::assertSame('full', (new Options())->toInternalFor(['parse'])->profile->value);
    }

    public function testAnExplicitDefaultValueStillRequiresItsOperation(): void
    {
        try {
            (new Options(profile: RenderProfile::Full))->toInternalFor(['parse']);
            self::fail('a render option must be refused by parse');
        } catch (OptionError $error) {
            self::assertSame('/profile', $error->path);
            self::assertSame('option profile is not read by this call', $error->getMessage());
        }
    }

    public function testAWithEditRetainsEarlierExplicitSelections(): void
    {
        $options = (new Options(profile: RenderProfile::Full))->withHeadingShift(0);
        try {
            $options->toInternalFor(['parse']);
            self::fail('the earlier render option must remain selected');
        } catch (OptionError $error) {
            self::assertSame('/headingShift', $error->path);
        }
        self::assertSame(0, $options->toInternalFor(['render'])->headingShift);
    }

    public function testHtmlImportDoesNotDropAnUnrelatedExplicitOption(): void
    {
        try {
            (new Options(maxNodes: 25, profile: RenderProfile::Full))->toHtmlImportArray();
            self::fail('a render option must be refused by HTML import');
        } catch (OptionError $error) {
            self::assertSame('/profile', $error->path);
        }
    }

    public function testExplicitNullIsRefusedWhereTheLegacyValidatorRequiresAnObject(): void
    {
        $cases = [
            ['/labels', static fn (): Options => new Options(labels: null)],
            ['/renderers', static fn (): Options => new Options(renderers: null)],
            ['/urlPolicy', static fn (): Options => new Options(urlPolicy: null)],
        ];
        foreach ($cases as [$path, $construct]) {
            try {
                $construct();
                self::fail('an explicit null must be refused');
            } catch (OptionError $error) {
                self::assertSame($path, $error->path);
            }
        }
    }

    public function testEveryPinnedOptionTracksAnExplicitDefaultSelection(): void
    {
        $defaults = new Options();
        foreach (array_keys(Tables::OPTIONS) as $name) {
            $value = $name === 'maxNodes' ? 1 : $defaults->{$name};
            $options = new Options(...[$name => $value]);
            try {
                $options->toInternalFor(['unread-stage']);
                self::fail('option ' . $name . ' was discarded');
            } catch (OptionError $error) {
                self::assertSame('/' . $name, $error->path);
            }
        }
    }
}
