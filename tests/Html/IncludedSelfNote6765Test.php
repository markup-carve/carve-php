<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\TestCase;

final class IncludedSelfNote6765Test extends TestCase
{
    public function testIncludedDefinitionCanBeReachedFromItsOwnBody(): void
    {
        $source = "{{ a.crv }}\n";
        $options = new Options(includes: new Includes(static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse(
            "[^a b]: x\n> [^a  b]: y\n",
            $request->path,
        )));

        $html = Carve::render(Carve::parse($source, $options));

        self::assertSame(Engine::render($source, $options), $html);
        self::assertStringContainsString('role="doc-endnotes"', $html);
        self::assertStringContainsString('href="#fnref1-2"', $html);
    }
}
