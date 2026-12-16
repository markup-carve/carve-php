<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\SemanticKey;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class DeniedSourceTest extends TestCase
{
    public function testBothRenderersUseRawSpans(): void
    {
        $extension = new ExtensionDefinition('a.b', '1', semanticKeys: [
            new SemanticKey('abbr', 'title'), new SemanticKey('time', 'datetime'), new SemanticKey('kbd'), new SemanticKey('q'),
        ]);
        foreach ([[], [$extension]] as $extensions) {
            $options = Opts::render(['extensions' => $extensions, 'urlPolicy' => ['allow' => ['https']]]);
            foreach (
                [
                    '[a](u){ping="ftp:x"}' => 'ftp:x',
                    '[a ping=ftp:x](u){ping="ftp:x"}' => 'ftp:x',
                    '[a](u){ping=ftp:xx ping=ftp:x}' => 'ftp:x',
                    '[a](u){ping="https:a\( ftp:x"}' => 'ftp:x',
                    '[a](u){ping="ftp:x\(y\)"}' => 'ftp:x\(y\)',
                    "[a][r]\n\n[r]: u {ping=ftp:x}" => 'ftp:x',
                    "[r]: u {ping=ftp:x}\n\n![a][r]" => 'ftp:x',
                    "[a][r]\n\n[r]: file:x\\(y\\) \"file:x(y)\"" => 'file:x\(y\)',
                ] as $source => $token
            ) {
                $start = strrpos($source, $token);
                $result = Carve::renderWithDiagnostics($source, ...$options);
                $finding = $result->diagnostics[0];
                self::assertSame($start, $finding->range?->startOffset, $source);
                self::assertSame($start + strlen($token), $finding->range?->endOffset, $source);
            }
        }
    }
}
