<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test;

use MarkupCarve\Carve\Test\Support\ClauseCaseFiles;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ClauseCaseFilesTest extends TestCase
{
    /**
     * @var list<string>
     */
    private array $created = [];

    protected function tearDown(): void
    {
        foreach (array_reverse($this->created) as $path) {
            is_dir($path) ? rmdir($path) : unlink($path);
        }
    }

    public function testAnEmptySplitDirectoryIsAnError(): void
    {
        $directory = $this->conformance([]);
        $this->makeDirectory($directory . '/clause-cases');
        $this->expectException(RuntimeException::class);
        ClauseCaseFiles::read($directory);
    }

    public function testSingleFileOfAnOlderPinStaysAsItStands(): void
    {
        $directory = $this->conformance(['clause-cases.json' => ['CC-010', 'CC-002']]);
        $this->assertSame(['CC-010', 'CC-002'], array_column(ClauseCaseFiles::read($directory), 'id'));
    }

    public function testSplitFilesMergeByCaseNumber(): void
    {
        $directory = $this->conformance([
            'clause-cases/C2-B-001.json' => ['CC-002', 'CC-1000'],
            'clause-cases/C2-W-001.json' => ['CC-010'],
        ]);
        $this->assertSame(['CC-002', 'CC-010', 'CC-1000'], array_column(ClauseCaseFiles::read($directory), 'id'));
    }

    /**
     * @param array<string, list<string>> $files
     */
    private function conformance(array $files): string
    {
        $directory = $this->makeDirectory(sys_get_temp_dir() . '/carve-clause-cases-' . bin2hex(random_bytes(6)));
        foreach ($files as $file => $ids) {
            $path = $directory . '/' . $file;
            if (!is_dir(dirname($path))) {
                $this->makeDirectory(dirname($path));
            }
            file_put_contents($path, json_encode(['cases' => array_map(static fn (string $id): array => ['id' => $id], $ids)]));
            $this->created[] = $path;
        }

        return $directory;
    }

    private function makeDirectory(string $path): string
    {
        mkdir($path);
        $this->created[] = $path;

        return $path;
    }
}
