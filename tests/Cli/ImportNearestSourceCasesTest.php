<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use MarkupCarve\Carve\Cli\Command;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-T-034 (carve#7524): a writer loss other than `writer-refused` keeps the nearest source; `--strict-losses` refuses.
 */
final class ImportNearestSourceCasesTest extends TestCase
{
    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function cases(): array
    {
        $spec = json_decode(
            (string)file_get_contents(__DIR__ . '/../../spec/conformance/clause-cases.json'),
            true,
            4096,
            JSON_THROW_ON_ERROR,
        );
        $ids = ['CC-2251', 'CC-2957', 'CC-3340', 'CC-2670', 'CC-2671'];
        $cases = [];
        foreach ($spec['cases'] as $case) {
            if (in_array($case['id'], $ids, true)) {
                $cases[$case['id']] = [$case];
            }
        }
        self::assertCount(count($ids), $cases);

        return $cases;
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('cases')]
    public function testPinnedCase(array $case): void
    {
        [$status, $stdout, $stderr] = self::runCase($case);
        $expected = $case['expected'];

        $this->assertSame($expected['status'], $status, 'status');
        $this->assertSame($expected['stdout'], $stdout, 'stdout');
        if (isset($expected['stderrCategory'])) {
            $this->assertStringStartsWith('carve[' . $expected['stderrCategory'] . ']:', $stderr);
        } else {
            $this->assertStringNotContainsString('carve[', $stderr);
            $this->assertSame(count($expected['stderrDiagnostics'] ?? []), substr_count($stderr, "\n"), 'stderr lines');
        }
        foreach ($expected['stderrDiagnostics'] ?? [] as $diagnostic) {
            $this->assertStringContainsString(
                $diagnostic['file'] . ': ' . ($diagnostic['severity'] ?? 'warning') . ' ' . $diagnostic['code'],
                $stderr,
            );
        }
    }

    /**
     * @param array<string, mixed> $case
     *
     * @return array{0: int, 1: string, 2: string}
     */
    private static function runCase(array $case): array
    {
        $directory = sys_get_temp_dir() . '/carve-import-nearest-' . bin2hex(random_bytes(8));
        mkdir($directory);
        foreach ($case['files'] ?? [] as $name => $content) {
            file_put_contents($directory . '/' . $name, $content['text']);
        }
        $previous = (string)getcwd();
        chdir($directory);
        $in = fopen('php://memory', 'r+');
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        self::assertNotFalse($in);
        self::assertNotFalse($out);
        self::assertNotFalse($err);
        fwrite($in, $case['stdin'] ?? '');
        rewind($in);
        try {
            $status = Command::main($case['args'], $in, $out, $err);
            rewind($out);
            rewind($err);

            return [$status, (string)stream_get_contents($out), (string)stream_get_contents($err)];
        } finally {
            chdir($previous);
            foreach (array_keys($case['files'] ?? []) as $name) {
                unlink($directory . '/' . $name);
            }
            rmdir($directory);
        }
    }
}
