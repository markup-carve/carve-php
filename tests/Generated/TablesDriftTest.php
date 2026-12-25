<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Generated;

use PHPUnit\Framework\TestCase;
use TableGenerator;

/**
 * The PHP tables are generated from spec/0.2/data; a hand edit or a changed data file fails here.
 */
final class TablesDriftTest extends TestCase
{
    /**
     * The data files that hold a change the pinned commit does not have yet.
     *
     * @var array
     */
    private const AHEAD_OF_PIN = ['cli.json', 'lint-model.json', 'lint-rules.json', 'smart-punctuation.json'];

    /**
     * @return void
     */
    public function testGeneratedTablesMatchSpecData(): void
    {
        $root = dirname(__DIR__, 2);
        require_once $root . '/scripts/TableGenerator.php';
        $this->assertSame(
            TableGenerator::generate($root . '/spec/data'),
            (string)file_get_contents($root . '/src/Generated/Tables.php'),
            'Tables.php is out of date: run php scripts/generate-tables.php',
        );
    }

    /**
     * The copy equals the commit in spec/PINNED, read from a `carve` clone next to the repository. A file in
     * `AHEAD_OF_PIN` has to differ, so a pin move that brings it also takes it out of the list.
     */
    public function testPinnedSpecDataMatchesClone(): void
    {
        $root = dirname(__DIR__, 2);
        $clone = dirname($root) . '/carve';
        $pin = explode(' ', (string)file_get_contents($root . '/spec/PINNED'))[1] ?? '';
        if (!file_exists($clone . '/.git') || self::git($clone, 'cat-file', '-e', $pin . '^{commit}') === null) {
            $this->markTestSkipped('no carve clone with the pinned commit next to the repository');
        }
        $files = array_map('basename', glob($root . '/spec/data/*.json') ?: []);
        $this->assertNotSame([], $files);
        $differ = [];
        foreach ($files as $file) {
            $pinned = self::git($clone, 'show', $pin . ':spec/0.2/data/' . $file);
            if ($pinned !== file_get_contents($root . '/spec/data/' . $file)) {
                $differ[] = $file;
            }
        }
        $this->assertSame(self::AHEAD_OF_PIN, $differ);
    }

    /**
     * What the git command prints in `$clone`, or null where it fails.
     */
    private static function git(string $clone, string ...$arguments): ?string
    {
        $command = ['git', '-C', $clone, ...array_values($arguments)];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if ($process === false) {
            return null;
        }
        $output = stream_get_contents($pipes[1]);

        return proc_close($process) === 0 && $output !== false ? $output : null;
    }
}
