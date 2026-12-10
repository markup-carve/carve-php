<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Generated\Option\ImportFormat;
use MarkupCarve\Carve\Generated\Option\PhpImport;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Import\ImportLimitError;
use MarkupCarve\Carve\Import\ImportLimitOption;
use MarkupCarve\Carve\OptionErrorReason;
use PHPUnit\Framework\TestCase;
use ReflectionException;
use ReflectionParameter;

/**
 * carve#8001, C2-M-114: `maxDepth` is an import option of `Options`, next to `maxNodes`, not a PHP companion switch.
 */
final class MaxDepthOption7145Test extends TestCase
{
    /**
     * @var string
     */
    private const QUOTE = '<blockquote><p>x</p></blockquote>';

    public function testAnImportPastTheDepthNamesTheOptionAndItsLimit(): void
    {
        try {
            Carve::importDocument(self::QUOTE, new Options(maxDepth: 1));
            self::fail('a depth of 1 must refuse the quote');
        } catch (ImportLimitError $error) {
            self::assertSame(ImportLimitOption::MaxDepth, $error->option);
            self::assertSame(1, $error->limit);
        }
    }

    public function testAnImportWithinTheDepthReturnsTheSource(): void
    {
        self::assertSame("> x\n", Carve::importDocument(self::QUOTE, new Options(maxDepth: 2))->source);
    }

    public function testTheCompanionHasNoDepth(): void
    {
        $this->expectException(ReflectionException::class);
        new ReflectionParameter([PhpImport::class, '__construct'], 'maxDepth');
    }

    public function testADepthForAnotherFormatIsUnread(): void
    {
        foreach ([ImportFormat::Gfm, ImportFormat::Markdown, ImportFormat::Djot, ImportFormat::Bbcode] as $from) {
            try {
                Carve::importDocument("x\n", new Options(maxDepth: 3), new PhpImport(from: $from));
                self::fail('maxDepth must be refused for ' . $from->value);
            } catch (CarveOptionError $error) {
                self::assertSame(['maxDepth', OptionErrorReason::UnreadOption], [$error->option, $error->reason], $from->value);
            }
        }
    }

    public function testADepthOutsideImportIsUnreadAndANegativeOneIsNoCount(): void
    {
        try {
            Carve::render("x\n", new Options(maxDepth: 3));
            self::fail('render does not read maxDepth');
        } catch (CarveOptionError $error) {
            self::assertSame(['maxDepth', OptionErrorReason::UnreadOption], [$error->option, $error->reason]);
        }
        $this->expectExceptionMessage('option maxDepth: not a count');
        new Options(maxDepth: -1);
    }
}
