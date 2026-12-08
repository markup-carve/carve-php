<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class LintIncludeValidationTest extends TestCase
{
    public function testInvalidIncludesStillFailWithoutAnIncludeOpener(): void
    {
        $this->expectException(CarveOptionError::class);
        $this->expectExceptionMessage('option includes: not a resolver or an object with a resolver');

        Engine::lint('plain', ['includes' => 'bad']);
    }

    public function testValidIncludesNeedNoSecondParseWithoutAnOpener(): void
    {
        self::assertSame([], Carve::lint('plain', Opts::of(['includes' => static fn (array $request): null => null])));
    }
}
