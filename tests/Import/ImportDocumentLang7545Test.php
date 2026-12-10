<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Cli\Command;
use MarkupCarve\Carve\Import\HtmlImporter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-T-034: a document `lang` or `dir` never refuses an import alone (carve#7545).
 */
final class ImportDocumentLang7545Test extends TestCase
{
    /**
     * @var string
     */
    private const LANG = "<stdin>: warning field-unspellable Carve source cannot spell the lang field of a document node here\n";

    /**
     * @var string
     */
    private const DIR = "<stdin>: warning field-unspellable Carve source cannot spell the dir field of a document node here\n";

    /**
     * @return array<string, array{string, string}>
     */
    public static function pages(): array
    {
        return [
            'whole page' => [
                "<!doctype html>\n<html lang=\"de\"><head><title>T</title></head><body><p>y</p></body></html>\n",
                "<stdin>:1:1: warning import-element-dropped Doctype dropped\n"
                    . "<stdin>:2:17: warning import-element-dropped HTML head dropped\n" . self::LANG,
            ],
            'dir on html' => ['<html dir="rtl"><body><p>y</p></body></html>', self::DIR],
            'both on body' => ['<body lang="de" dir="ltr"><p>y</p></body>', self::LANG . self::DIR],
            'lang on html and body' => ['<html lang="en"><body lang="de"><p>y</p></body></html>', self::LANG],
            'both on html and body' => [
                '<html lang="en" dir="rtl"><body lang="de" dir="ltr"><p>y</p></body></html>',
                self::LANG . self::DIR,
            ],
        ];
    }

    #[DataProvider('pages')]
    public function testImportsThePageAndReportsTheLoss(string $html, string $stderr): void
    {
        self::assertSame([0, "y\n", $stderr], self::import($html));
    }

    public function testStrictLossesFailTheFile(): void
    {
        [$status, $out, $err] = self::import('<html lang="de"><body><p>y</p></body></html>', '--strict-losses');
        self::assertSame([1, ''], [$status, $out]);
        self::assertStringStartsWith('carve[render-loss]:', $err);
    }

    public function testAnAllowedCodeIsNotReported(): void
    {
        $html = '<html lang="en"><body><p>y</p></body></html>';
        self::assertSame([0, "y\n", ''], self::import($html, '--allow-loss', 'field-unspellable'));
        self::assertSame([0, "y\n", ''], self::import($html, '--allow-loss', 'field-unspellable', '--strict-losses'));
    }

    public function testALossPastTheCapDoesNotRefuse(): void
    {
        [$status, $out] = self::import('<html lang="en"><body><p>y</p></body></html>', '--max-render-losses', '0');
        self::assertSame([0, "y\n"], [$status, $out]);
    }

    /**
     * C2-T-034 (carve#7524): another writer loss no longer refuses either; the source is written and the run ends 0.
     */
    public function testAnotherWriterLossWritesTheNearestSource(): void
    {
        $html = '<html lang="de"><body><table><tr><th>A</th><th scope="row">B</th></tr><tr><td>1</td><td>2</td></tr></table></body></html>';
        foreach ([[], ['--max-render-losses', '0']] as $args) {
            [$status, $out, $err] = self::import($html, ...$args);
            self::assertSame([0, "{body-rows=1 body-header-rows=1}\n| A | B |\n| 1 | 2 |\n"], [$status, $out]);
            self::assertStringNotContainsString('carve[', $err);
        }
    }

    public function testTheLibraryStillCallsItARefusingLoss(): void
    {
        self::assertTrue(HtmlImporter::lossFlags(Carve::importDocument('<html lang="de"><body><p>y</p></body></html>'))->refusing);
    }

    public function testTheLibxmlParserReportsOnlyADoctypeOfTheInput(): void
    {
        $page = '<html lang="de"><body><p>y</p></body></html>';
        self::assertSame(['field-unspellable'], HtmlImporter::import($page, legacyParser: true)->codes());
        self::assertSame(
            ['import-element-dropped', 'field-unspellable'],
            HtmlImporter::import('<!doctype html>' . $page, legacyParser: true)->codes(),
        );
    }

    /**
     * @return array{int, string, string}
     */
    private static function import(string $html, string ...$args): array
    {
        $in = fopen('php://memory', 'r+');
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        self::assertNotFalse($in);
        self::assertNotFalse($out);
        self::assertNotFalse($err);
        fwrite($in, $html);
        rewind($in);
        $status = Command::main(['import', '--from=html', ...array_values($args)], $in, $out, $err);
        rewind($out);
        rewind($err);

        return [$status, (string)stream_get_contents($out), (string)stream_get_contents($err)];
    }
}
