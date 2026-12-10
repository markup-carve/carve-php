<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Json;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Json\CarveTreeError;
use MarkupCarve\Carve\Json\TreeErrorReason;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class MalformedMigrationJsonTest extends TestCase
{
    public function testMalformedJsonUsesTreeError(): void
    {
        foreach (['{bad', '{', '[', '"unterminated'] as $input) {
            try {
                Carve::migrateTree(Opts::json($input));
                self::fail('Expected a tree error for ' . $input);
            } catch (CarveTreeError $error) {
                self::assertSame(TreeErrorReason::JsonSyntax, $error->reason);
                self::assertSame('', $error->path);
            }
        }
    }
}
