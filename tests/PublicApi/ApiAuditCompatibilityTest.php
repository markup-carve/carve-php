<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Cli\Command;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\ProseMirror\ProseMirrorRenderer;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class ApiAuditCompatibilityTest extends TestCase
{
    public function testHtmlImportRefusesUnknownAndRetiredOptions(): void
    {
        foreach (['surprise', 'alignmentClasses', 'maxDiagnostics'] as $name) {
            foreach ([Engine::importHtml(...), Engine::importDocument(...)] as $import) {
                try {
                    $import('<p>x</p>', [$name => true]);
                    self::fail('accepted ' . $name);
                } catch (CarveOptionError $error) {
                    self::assertStringContainsString($name, $error->getMessage());
                    if ($name === 'maxDiagnostics') {
                        self::assertStringContainsString('maxLosses', $error->getMessage());
                    }
                    if ($name === 'alignmentClasses') {
                        self::assertStringContainsString('transform imported alignment', $error->getMessage());
                    }
                }
            }
        }
    }

    public function testDjotCanKeepPublishedHeadingIds(): void
    {
        self::assertSame(
            "{#custom}\n= Heading\n",
            Carve::importDocument("# Heading\n", ...Opts::import(['from' => 'djot', 'preserveHeadingIds' => ['custom']]))->source,
        );
    }

    public function testProseMirrorJsonFlagsReachEncoder(): void
    {
        $renderer = new ProseMirrorRenderer();
        $tree = Carve::parse('x');
        self::assertStringNotContainsString("\n", $renderer->renderJson(Opts::document($tree)));
        self::assertStringContainsString("\n", $renderer->renderJson(Opts::document($tree), JSON_PRETTY_PRINT));
    }

    public function testSourceLessCliDiagnosticHasNoInventedCoordinates(): void
    {
        $tree = '{"type":"document","astVersion":"3.0","children":[{"type":"raw_block","format":"latex","value":"x\\n"}]}';
        [$status, , $error] = self::cli(['render', '--from-ast', '-'], $tree);
        self::assertSame(0, $status);
        self::assertStringContainsString('<stdin>: warning raw-format-dropped', $error);
        self::assertStringNotContainsString('<stdin>:1:1:', $error);
    }

    public function testImportCliAbbreviationSwitches(): void
    {
        $input = "*[HTML]: Hyper Text\n\nHTML\n";
        self::assertSame(
            [0, $input, ''],
            self::cli(['import', '--from', 'markdown', '--abbreviations'], $input),
        );
        [$status, $source] = self::cli(['import', '--from', 'markdown', '--no-abbreviations'], $input);
        self::assertSame(0, $status);
        self::assertNotSame($input, $source);
        self::assertSame(0, self::cli(['import', '--from', 'html', '--no-abbreviations'], '<p>x</p>')[0]);
        self::assertSame(0, self::cli(['import', '--from', 'djot', '--no-abbreviations'], "# x\n")[0]);
    }

    /**
     * @param list<string> $args
     * @param string $input
     *
     * @return array{int, string, string}
     */
    private static function cli(array $args, string $input): array
    {
        $in = fopen('php://memory', 'r+');
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        self::assertIsResource($in);
        self::assertIsResource($out);
        self::assertIsResource($err);
        fwrite($in, $input);
        rewind($in);
        $status = Command::main($args, $in, $out, $err);
        rewind($out);
        rewind($err);

        return [$status, (string)stream_get_contents($out), (string)stream_get_contents($err)];
    }
}
