<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Generated\Option\HeadingIds;
use MarkupCarve\Carve\Generated\Option\Includes;
use MarkupCarve\Carve\Generated\Option\RenderProfile;
use MarkupCarve\Carve\Generated\Option\RuleState;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class PreparedLintTest extends TestCase
{
    public function testPreparedLintRetainsItsDocumentAcrossCalls(): void
    {
        $source = "= Alpha\n\nSee [a](#alpha).\n";
        $handle = Carve::prepareLint($source, new Options(headingIds: HeadingIds::Lower));
        $before = Carve::encodeTree($handle->document());

        self::assertSame([], Carve::lint($handle));
        self::assertSame([], Carve::lint($handle));
        self::assertSame($before, Carve::encodeTree($handle->document()));
        self::assertSame(Carve::encodeTree(Carve::parse($source, Opts::of(['headingIds' => 'lower']))), $before);
    }

    public function testLintOptionsBelongToPreparation(): void
    {
        $handle = Carve::prepareLint("Text.\n");
        $this->expectException(CarveOptionError::class);
        $this->expectExceptionMessage('options belong to prepareLint');
        Carve::lint($handle, Opts::of(['upgrade' => true]));
    }

    public function testPreparationRejectsAnExplicitRenderOnlyOption(): void
    {
        try {
            Carve::prepareLint('Text.', new Options(profile: RenderProfile::Full));
            self::fail('a render option must be refused by prepareLint');
        } catch (CarveOptionError $error) {
            self::assertSame('/profile', $error->path);
        }
    }

    public function testTypedLintOptionsMatchTheCurrentLintResult(): void
    {
        $source = "[missing][]\n";
        $rules = ['unresolved-reference-link' => RuleState::Off];
        $typed = new Options(rules: $rules);

        self::assertEquals(
            Carve::lint($source, Opts::of(['rules' => ['unresolved-reference-link' => 'off']])),
            Carve::lint($source, Opts::of($typed)),
        );
    }

    public function testPreparedAndDirectLintReportTheSameFindings(): void
    {
        $source = "{#same}\nA.\n\n{#same}\nB.\n";
        $direct = Carve::lint($source);
        $handle = Carve::prepareLint($source);
        self::assertSame(['duplicate-id'], array_map(static fn ($entry): string => $entry->code, $direct));
        self::assertEquals($direct, Carve::lint($handle));
        self::assertEquals($direct, Carve::lint($handle));
    }

    public function testPreparedLintKeepsEmptyTableCellsInTheDocument(): void
    {
        $source = "|a|b|\n|||\n";
        $handle = Carve::prepareLint($source);
        $before = Carve::encodeTree($handle->document());

        self::assertEquals(Carve::lint($source), Carve::lint($handle));
        self::assertSame($before, Carve::encodeTree($handle->document()));
        self::assertEquals(Carve::lint($source), Carve::lint($handle));
        self::assertSame($before, Carve::encodeTree($handle->document()));
    }

    public function testPreparedLintKeepsIncludeFindingsInTheSameOrder(): void
    {
        $source = "{{ part.crv }}\n";
        $resolver = static fn (array $request): array => ['text' => "[missing][]\n", 'id' => 'mem:' . $request['path']];
        $direct = Carve::lint($source, Opts::of(['includes' => ['resolver' => $resolver]]));
        $handle = Carve::prepareLint($source, new Options(includes: new Includes(Opts::typedResolver($resolver))));
        $before = Carve::encodeTree($handle->document());

        self::assertEquals($direct, Carve::lint($handle));
        self::assertSame($before, Carve::encodeTree($handle->document()));
    }
}
