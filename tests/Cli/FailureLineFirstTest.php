<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use MarkupCarve\Carve\Cli\Command;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * C2-T-039: the first failure line opens standard error; the diagnostics of the files follow in input order.
 */
final class FailureLineFirstTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/carve-first-' . bin2hex(random_bytes(5));
        mkdir($this->dir);
        file_put_contents($this->dir . '/fix.crv', "**bold**\n");
        file_put_contents($this->dir . '/long.crv', str_repeat('word ', 30000));
        foreach (['a', 'b'] as $name) {
            file_put_contents($this->dir . '/' . $name . '.html', '<p>' . $name . '<script>x</script></p>');
            file_put_contents($this->dir . '/' . $name . '.crv', "[x](javascript:x)\n");
        }
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), array_filter((array)glob($this->dir . '/*'), is_string(...)));
        rmdir($this->dir);
    }

    /**
     * @param array<string> $args With DIR for the test's folder.
     * @param int $status
     * @param array<string> $starts What each line starts with.
     */
    #[TestWith([
        ['import', '--from', 'html', 'DIR/a.html', 'DIR/b.html', 'DIR/none'],
        2,
        ['carve[input-unreadable]: DIR/none', 'DIR/a.html', 'DIR/b.html'],
    ])]
    #[TestWith([
        ['render', 'DIR/a.crv', 'DIR/b.crv', 'DIR/none'],
        2,
        ['carve[input-unreadable]: DIR/none', 'DIR/a.crv', 'DIR/b.crv'],
    ])]
    #[TestWith([
        ['render', '--to', 'markdown', 'DIR/a.crv', 'DIR/none'],
        2,
        ['carve[input-unreadable]: DIR/none', 'DIR/a.crv'],
    ])]
    #[TestWith([
        ['fix', 'DIR/fix.crv', 'DIR/none'],
        2,
        ['carve[input-unreadable]: DIR/none', 'DIR/fix.crv: fixed '],
    ])]
    #[TestWith([
        ['render', '-o', 'DIR/no/out', 'DIR/a.crv'],
        2,
        ['carve[output-unwritable]: DIR/no/out', 'DIR/a.crv'],
    ])]
    #[TestWith([
        ['import', '--from', 'html', '-o', 'DIR/no/out', 'DIR/a.html'],
        2,
        ['carve[output-unwritable]: DIR/no/out', 'DIR/a.html'],
    ])]
    #[TestWith([
        ['render', '-o', 'DIR/no/out', 'DIR/a.crv', 'DIR/none'],
        2,
        ['carve[input-unreadable]: DIR/none', 'DIR/a.crv', 'carve[output-unwritable]: DIR/no/out'],
    ])]
    #[TestWith([
        ['import', '--from', 'html', '-o', 'DIR/no/out', 'DIR/a.html', 'DIR/none'],
        2,
        ['carve[input-unreadable]: DIR/none', 'DIR/a.html', 'carve[output-unwritable]: DIR/no/out'],
    ])]
    #[TestWith([
        ['render', '--profile', 'comment', '-o', 'DIR/no/out', 'DIR/fix.crv', 'DIR/long.crv'],
        2,
        ['carve[input-invalid]: the source exceeds', 'carve[output-unwritable]: DIR/no/out'],
    ])]
    #[TestWith([
        ['import', '--from', 'html', '--report-losses', 'DIR/no/report', 'DIR/a.html'],
        2,
        ['carve[output-unwritable]: DIR/no/report', 'DIR/a.html'],
    ])]
    #[TestWith([
        ['render', '--report-losses', 'DIR/no/report', 'DIR/a.crv'],
        2,
        ['carve[output-unwritable]: DIR/no/report', 'DIR/a.crv'],
    ])]
    #[TestWith([
        ['import', '--from', 'html', '--report-losses', '-', 'DIR/a.html'],
        0,
        ['DIR/a.html', '{"files":'],
    ])]
    #[TestWith([
        ['render', '--report-losses', '-', 'DIR/a.crv'],
        0,
        ['DIR/a.crv', '{"files":'],
    ])]
    public function testTheFirstFailureOpensStandardError(array $args, int $status, array $starts): void
    {
        $streams = [];
        for ($i = 0; $i < 3; $i++) {
            $stream = fopen('php://memory', 'r+');
            self::assertNotFalse($stream);
            $streams[] = $stream;
        }

        self::assertSame($status, Command::main(str_replace('DIR', $this->dir, $args), ...$streams));
        rewind($streams[2]);
        $lines = explode("\n", trim((string)stream_get_contents($streams[2])));
        self::assertCount(count($starts), $lines, implode("\n", $lines));
        foreach ($starts as $at => $start) {
            self::assertStringStartsWith(str_replace('DIR', $this->dir, $start), $lines[$at]);
        }
    }

    public function testAnImportReportMayNotBeTheOutputUnderAnotherName(): void
    {
        [$in, $out, $err] = array_map(static fn () => fopen('php://memory', 'r+'), range(0, 2));
        self::assertIsResource($in);
        self::assertIsResource($out);
        self::assertIsResource($err);
        $args = ['import', '--from', 'html', '-o', $this->dir . '/no/../x', '--report-losses', $this->dir . '/x', $this->dir . '/a.html'];

        self::assertSame(2, Command::main($args, $in, $out, $err));
        self::assertFileDoesNotExist($this->dir . '/x');
        rewind($err);
        self::assertStringStartsWith('carve[usage]: ', (string)stream_get_contents($err));
    }
}
