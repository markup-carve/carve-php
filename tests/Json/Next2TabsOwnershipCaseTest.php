<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Json;

use MarkupCarve\Carve\Json\CarveTreeError;
use MarkupCarve\Carve\Json\TreeReader;
use MarkupCarve\Carve\Test\Support\ClauseCaseFiles;
use PHPUnit\Framework\TestCase;

final class Next2TabsOwnershipCaseTest extends TestCase
{
    public function testDeclaredTabOutsideTabsIsRefused(): void
    {
        $spec = ClauseCaseFiles::read();
        $case = array_values(array_filter($spec, static fn (array $entry): bool => $entry['id'] === 'CC-468'))[0];
        try {
            TreeReader::read(json_encode($case['tree'], JSON_THROW_ON_ERROR), ['extensions' => $case['options']['extensions']]);
            self::fail('CC-468 must be refused');
        } catch (CarveTreeError $error) {
            self::assertSame('/children/0', $error->path);
        }
    }
}
