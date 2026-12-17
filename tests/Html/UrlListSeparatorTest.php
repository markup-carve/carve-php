<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Option\UrlPolicy;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\TestCase;

final class UrlListSeparatorTest extends TestCase
{
    public function testVerticalTabStaysInsideTheSchemeToken(): void
    {
        $deny = new Options(urlPolicy: new UrlPolicy(deny: ['demo', 'file']));
        $allow = new Options(urlPolicy: new UrlPolicy(allow: ['https']));
        foreach (['attributionsrc', 'background', 'imagesrcset', 'ping', 'srcset'] as $name) {
            $result = Carve::renderWithDiagnostics('[x](ok){' . $name . "=\"de\x0bmo:path3425\"}", $deny);
            self::assertSame("<p><a href=\"ok\" $name=\"\">x</a></p>", $result->html);
            self::assertCount(1, $result->diagnostics);
            self::assertSame('destination-denied', $result->diagnostics[0]->code->value);

            $result = Carve::renderWithDiagnostics('[x](ok){' . $name . "=\"ht\x0btps:path3902\"}", $allow);
            self::assertSame("<p><a href=\"ok\" $name=\"ht�tps:path3902\">x</a></p>", $result->html);
            self::assertCount(0, $result->diagnostics);
        }
    }
}
