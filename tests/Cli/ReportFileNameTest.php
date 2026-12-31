<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use FilesystemIterator;
use MarkupCarve\Carve\Cli\Command;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * A report holds the name of an input that is not UTF-8 with U+FFFD in it, and the run ends as it does without the report.
 */
final class ReportFileNameTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        if (in_array(PHP_OS_FAMILY, ['Windows', 'Darwin'], true)) {
            self::markTestSkipped('the file system takes no such name');
        }
        $this->dir = sys_get_temp_dir() . '/carve-name-' . bin2hex(random_bytes(5));
        mkdir($this->dir . '/docs', 0777, true);
        file_put_contents($this->dir . '/a.html', '<b>a</b>');
        file_put_contents($this->dir . "/\xff.html", '<b>b</b><script>x</script>');
        file_put_contents($this->dir . '/a.crv', "a\n");
        file_put_contents($this->dir . "/\xff.crv", "[x](javascript:x)\n");
        file_put_contents($this->dir . '/copy.crv', "[x](javascript:x)\n");
        file_put_contents($this->dir . "/docs/\xff.md", "a\n");
        file_put_contents($this->dir . '/out', 'kept');
    }

    protected function tearDown(): void
    {
        if (!isset($this->dir)) {
            return;
        }
        $entries = new RecursiveDirectoryIterator($this->dir, FilesystemIterator::SKIP_DOTS | FilesystemIterator::CURRENT_AS_PATHNAME);
        foreach (new RecursiveIteratorIterator($entries, RecursiveIteratorIterator::CHILD_FIRST) as $path) {
            self::assertIsString($path);
            is_dir($path) ? rmdir($path) : unlink($path);
        }
        rmdir($this->dir);
    }

    /**
     * @param array<string> $output
     */
    #[TestWith([[]])]
    #[TestWith([['-o', 'DIR/out']])]
    public function testAnImportReportsTheName(array $output): void
    {
        $args = ['import', '--from', 'html', ...$output, 'DIR/a.html', "DIR/\xff.html", 'DIR/a.html'];
        $plain = $this->carve($args);
        $file = $output === [] ? '' : file_get_contents($this->dir . '/out');

        self::assertSame($plain, $this->carve([...$args, '--report-losses', 'DIR/report']));

        self::assertSame(0, $plain[0]);
        self::assertSame("*a*\n*b*\n*a*\n", $plain[1] . $file);
        self::assertSame($file, $output === [] ? '' : file_get_contents($this->dir . '/out'));
        self::assertSame(["{$this->dir}/a.html", "{$this->dir}/\u{FFFD}.html", "{$this->dir}/a.html"], $this->names('report'));
    }

    public function testAnImportWritesTheReportToStandardError(): void
    {
        [$status, $out, $err] = $this->carve(['import', '--from', 'html', '--report-losses', '-', "DIR/\xff.html"]);

        self::assertSame([0, "*b*\n"], [$status, $out]);
        self::assertStringContainsString($this->named("{\"files\":[{\"file\":\"DIR/\u{FFFD}.html\","), $err);
    }

    public function testAnImportReplacesAnOutputThatIsTheInput(): void
    {
        $file = "DIR/\xff.html";
        $args = ['import', '--from', 'html', '--report-losses', 'DIR/report', '-o', $file, 'DIR/a.html', $file];

        self::assertSame(0, $this->carve($args)[0]);
        self::assertStringEqualsFile($this->dir . "/\xff.html", "*a*\n*b*\n");
    }

    #[TestWith(['--report-losses'])]
    #[TestWith(['--report-includes'])]
    public function testARenderReportsTheName(string $flag): void
    {
        file_put_contents($this->dir . "/\xff.crv", "{{ a.crv }}\n");
        [$status, , $err] = $this->carve(['render', $flag, 'DIR/report', '-o', 'DIR/out', 'DIR/a.crv', "DIR/\xff.crv"]);

        self::assertSame([0, ''], [$status, $err]);
        self::assertStringEqualsFile($this->dir . '/out', "<p>a</p>\n<p>a</p>\n");
        self::assertSame(["{$this->dir}/a.crv", "{$this->dir}/\u{FFFD}.crv"], $this->names('report'));
    }

    public function testLintJsonHoldsTheName(): void
    {
        [$status, $out, $err] = $this->carve(['lint', '--json', "DIR/\xff.crv"]);

        self::assertSame('', $err);
        self::assertSame($this->carve(['lint', '--json', 'DIR/copy.crv'])[0], $status);
        self::assertStringContainsString($this->named("\"file\": \"DIR/\u{FFFD}.crv\""), $out);
    }

    /**
     * @param array<string> $flags
     */
    #[TestWith([[]])]
    #[TestWith([['--report-losses', 'DIR/report']])]
    public function testADirectoryImportReportsTheName(array $flags): void
    {
        [$status, , $err] = $this->carve(['import', '--from', 'gfm', '--directory', 'DIR/docs', '-o', 'DIR/new', ...$flags]);

        self::assertSame([0, ''], [$status, $err]);
        self::assertStringEqualsFile($this->dir . "/new/\xff.crv", "a\n");
        $report = (string)file_get_contents($this->dir . '/new/migration-report.json');
        self::assertStringContainsString("\"source\": \"\u{FFFD}.md\"", $report);
        self::assertStringContainsString("\"output\": \"\u{FFFD}.crv\"", $report);
        if ($flags !== []) {
            self::assertSame(["{$this->dir}/docs/\u{FFFD}.md"], $this->names('report'));
        }
    }

    public function testADirectoryImportTellsTwoSuchNamesApart(): void
    {
        file_put_contents($this->dir . "/docs/\xfe.md", "b\n");

        [$status, , $err] = $this->carve(['import', '--from', 'gfm', '--directory', 'DIR/docs', '-o', 'DIR/new']);

        self::assertSame([0, ''], [$status, $err]);
        self::assertStringEqualsFile($this->dir . "/new/\xff.crv", "a\n");
        self::assertStringEqualsFile($this->dir . "/new/\xfe.crv", "b\n");
    }

    /**
     * @return array<mixed> The file names of a report.
     */
    private function names(string $report): array
    {
        $data = json_decode((string)file_get_contents($this->dir . '/' . $report), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertIsArray($data['files']);

        return array_column($data['files'], 'file');
    }

    /**
     * @param array<string> $args With DIR for the test's folder.
     *
     * @return array{int, string, string}
     */
    private function carve(array $args): array
    {
        $streams = [];
        for ($i = 0; $i < 3; $i++) {
            $stream = fopen('php://memory', 'r+');
            self::assertNotFalse($stream);
            $streams[] = $stream;
        }
        $status = Command::main(array_map($this->named(...), $args), ...$streams);
        rewind($streams[1]);
        rewind($streams[2]);

        return [$status, (string)stream_get_contents($streams[1]), (string)stream_get_contents($streams[2])];
    }

    private function named(string $text): string
    {
        return str_replace('DIR', $this->dir, $text);
    }
}
