<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test;

use MarkupCarve\Carve\Test\Support\ClauseCaseFiles;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ClauseCaseFilesTest extends TestCase
{
    private string $directory = '';

    protected function tearDown(): void
    {
        foreach ([...glob($this->directory . '/clause-cases/*') ?: [], ...glob($this->directory . '/*.json') ?: []] as $file) {
            unlink($file);
        }
        if (is_dir($this->directory . '/clause-cases')) {
            rmdir($this->directory . '/clause-cases');
        }
        rmdir($this->directory);
    }

    public function testAnEmptySplitDirectoryIsAnError(): void
    {
        $directory = $this->conformance([]);
        mkdir($directory . '/clause-cases');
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
        $this->directory = sys_get_temp_dir() . '/carve-clause-cases-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
        foreach ($files as $file => $ids) {
            $path = $this->directory . '/' . $file;
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path));
            }
            file_put_contents($path, json_encode(['cases' => array_map(static fn (string $id): array => ['id' => $id], $ids)]));
        }

        return $this->directory;
    }
}
