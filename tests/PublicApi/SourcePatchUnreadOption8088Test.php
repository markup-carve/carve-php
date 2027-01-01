<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use Closure;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Option\HeadingIds;
use MarkupCarve\Carve\OptionErrorReason;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\SourcePatch\SourceSnapshot;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-H-137, C2-T-005: a source patch refuses an option of the catalog that it does not read as unread, not as unknown.
 */
final class SourcePatchUnreadOption8088Test extends TestCase
{
    /**
     * @param \Closure(\MarkupCarve\Carve\Options): mixed $call
     */
    #[DataProvider('calls')]
    public function testAKnownOptionIsUnread(Closure $call): void
    {
        try {
            $call(new Options(headingIds: HeadingIds::Off));
            self::fail('The option was taken.');
        } catch (CarveOptionError $error) {
            self::assertSame(
                ['headingIds', '/headingIds', OptionErrorReason::UnreadOption],
                [$error->option, $error->path, $error->reason],
            );
        }
    }

    /**
     * @return iterable<string, array{\Closure(\MarkupCarve\Carve\Options): mixed}>
     */
    public static function calls(): iterable
    {
        yield 'formatSourcePatch' => [static fn (Options $options): mixed => Carve::formatSourcePatch("a\n", $options)];

        $parsed = Carve::parseWithLayout("a\n");
        $snapshot = new SourceSnapshot("a\n", $parsed->tree, $parsed->layout);

        $target = Carve::parse("b\n");

        yield 'createSourcePatch' => [static fn (Options $options): mixed => Carve::createSourcePatch($snapshot, $target, $options)];
    }
}
