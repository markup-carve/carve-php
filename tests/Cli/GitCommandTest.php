<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class GitCommandTest extends TestCase
{
    /**
     * @var string
     */
    private const FILE = 'chapter one.crv';

    private string $directory;

    protected function tearDown(): void
    {
        $this->cleanRepository();
    }

    private function cleanRepository(): void
    {
        if (!isset($this->directory)) {
            return;
        }
        $walk = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($walk as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->directory);
        unset($this->directory);
    }

    private function repository(): void
    {
        $this->cleanRepository();
        $this->directory = sys_get_temp_dir() . '/carve git ' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->directory, 0700));
        $this->git('init', '-q', '-b', 'trunk');
        $this->git('config', 'user.name', 'Test');
        $this->git('config', 'user.email', 'test@example.invalid');
        $this->git('config', 'commit.gpgsign', 'false');
        $cli = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/bin/carve') . ' git';
        $this->git('config', 'diff.carve.command', $cli . ' diff');
        $this->git('config', 'merge.carve.driver', $cli . ' merge --markers %O %A %B %P');
        $this->save("*.crv diff=carve merge=carve\n", '.gitattributes');
    }

    private function save(string $text, string $name = self::FILE): void
    {
        self::assertSame(strlen($text), file_put_contents($this->directory . '/' . $name, $text));
    }

    /**
     * @param list<string> $args
     * @param int $status
     *
     * @return array{string, string}
     */
    private function execute(array $args, int $status): array
    {
        $env = ['PATH' => getenv('PATH'), 'HOME' => $this->directory, 'GIT_CONFIG_NOSYSTEM' => '1', 'GIT_CONFIG_GLOBAL' => '/dev/null'];
        $process = proc_open($args, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->directory, $env);
        self::assertIsResource($process);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $actual = proc_close($process);
        self::assertIsString($out);
        self::assertIsString($err);
        self::assertSame($status, $actual, $err . $out);

        return [$out, $err];
    }

    private function git(string ...$args): string
    {
        return $this->execute(['git', ...$args], 0)[0];
    }

    /**
     * @return array{string, string}
     */
    private function driver(int $status, string ...$args): array
    {
        return $this->execute([PHP_BINARY, dirname(__DIR__, 2) . '/bin/carve', 'git', ...$args], $status);
    }

    public function testGitDiff(): void
    {
        $this->repository();
        $this->save("one two\n");
        $this->git('add', '.');
        self::assertStringContainsString('add "/children/0"', $this->git('diff', '--cached'));
        $this->git('commit', '-qm', 'base');
        $this->save("one\ntwo\n");
        self::assertSame('', $this->git('diff'));
        $this->save("one three\n");
        self::assertSame(
            "diff --carve \"chapter one.crv\"\nreplace \"/children/0/children/0/value\" \"one three\"\n",
            $this->git('diff'),
        );
        $this->git('update-index', '--force-remove', self::FILE);
        self::assertStringContainsString('remove "/children/0"', $this->git('diff', '--cached'));
    }

    public function testThreeWayMergesThroughGit(): void
    {
        foreach (
            [
                ["a\nb\nc\n", "A\nb\nc\n", "a\nb\nC\n", "A\nb\nC\n"],
                ["one two\n", "one\ntwo\n", "one three\n", "one three\n"],
                ["- one\n  - two\n", "- one\n   - two\n", "- one\n  - three\n", "- one\n  - three\n"],
                ["#   Title\n\nBody\n", "= Title\n\nBody\n", "#   Title\n\nEdited\n", "= Title\n\nEdited\n"],
                ["a\n\nb\n", "A\n\nb\n", "a\n\nB\n", "A\n\nB\n"],
                ["a\n", "b\n", "c\n", "<<<<<<< ours\nb\n=======\nc\n>>>>>>> theirs\n"],
            ] as [$base, $ours, $theirs, $expected]
        ) {
            $this->repository();
            $this->save($base);
            $this->git('add', '.');
            $this->git('commit', '-qm', 'base');
            $this->git('checkout', '-qb', 'topic');
            $this->save($theirs);
            $this->git('commit', '-qam', 'theirs');
            $this->git('checkout', '-q', 'trunk');
            $this->save($ours);
            $this->git('commit', '-qam', 'ours');
            $conflict = str_starts_with($expected, '<<<<<<<');
            $this->execute(['git', 'merge', '--no-edit', 'topic'], $conflict ? 1 : 0);
            self::assertSame($expected, file_get_contents($this->directory . '/' . self::FILE));
            if ($conflict) {
                self::assertSame($ours, $this->git('show', ':2:' . self::FILE));
                self::assertStringContainsString('Unmerged path', $this->git('diff', '--cached'));
            }
        }
    }

    public function testPreserveBytes(): void
    {
        $this->repository();
        $this->save("a\n", 'base');
        $this->save("one\ntwo\r\n");
        $this->save("one two\n", 'other');
        $this->driver(0, 'merge', 'base', self::FILE, 'other', '--help');
        $this->save('', 'other');
        [, $error] = $this->driver(1, 'merge', 'base', self::FILE, 'other', '--version');
        self::assertStringContainsString('"--version": delete-edit', $error);
        $this->driver(2, 'merge', 'base', self::FILE, 'missing');
        $this->save("\xff", 'invalid');
        $this->driver(2, 'merge', '--markers', 'base', self::FILE, 'invalid');
        self::assertSame("one\ntwo\r\n", file_get_contents($this->directory . '/' . self::FILE));
    }

    public function testDisplayAndOpaquePaths(): void
    {
        $this->repository();
        $this->save("one two\n");
        foreach (["one\\\ntwo", "{.lead}\none two", '[one](url) two', 'two one', str_repeat('x', 500)] as $text) {
            $this->save($text, 'after');
            [$diff] = $this->driver(0, 'diff', "--help\nfile", self::FILE, '.', '.', 'after', '.', '.');
            self::assertStringContainsString('diff --carve "--help\nfile"', $diff);
            self::assertStringNotContainsString(str_repeat('x', 161), $diff);
        }
        $this->driver(2, 'diff', '--json', 'extra');
        self::assertStringContainsString('Usage:', $this->driver(0, '-h')[0]);
        self::assertStringContainsString('carve-php', $this->driver(0, '-V')[0]);
        $this->save("![a](url)\n%% note\n\nBody\n");
        $this->git('add', self::FILE, '.gitattributes');
        $this->git('commit', '-qm', 'base');
        $this->git('mv', self::FILE, 'new name.crv');
        $this->save("![a](url)\n%% note\n\nEdited\n", 'new name.crv');
        $this->git('add', 'new name.crv');
        self::assertStringContainsString('-> "new name.crv"', $this->git('diff', '--cached', '-M'));
    }

    public function testHelpOfTheSubcommands(): void
    {
        $this->repository();
        $usage = "Usage: carve git diff PATH OLD_FILE OLD_HEX OLD_MODE NEW_FILE NEW_HEX NEW_MODE\n"
            . "       carve git merge [--markers] BASE OURS THEIRS [PATH]\n";
        foreach ([['--help'], ['-h'], ['diff', '--help'], ['diff', '-h'], ['merge', '--help'], ['merge', '-h']] as $args) {
            self::assertSame([$usage, ''], $this->driver(0, ...$args), implode(' ', $args));
        }
        self::assertSame(["Unmerged path \"notes.crv\"\n", ''], $this->driver(0, 'diff', 'notes.crv'));
    }

    public function testAnUnmergedPathMayBeNamedLikeAFlag(): void
    {
        $this->repository();
        file_put_contents($this->directory . '/-h', "a\n");
        $blob = trim($this->git('hash-object', '-w', '--', '-h'));
        $entries = $this->directory . '/entries';
        file_put_contents($entries, "100644 {$blob} 1\t-h\n100644 {$blob} 2\t-h\n100644 {$blob} 3\t-h\n");
        $command = 'git -C ' . escapeshellarg($this->directory) . ' update-index --index-info < ' . escapeshellarg($entries);
        exec($command, result_code: $status);
        self::assertSame(0, $status);
        file_put_contents($this->directory . '/.gitattributes', "* diff=carve\n");

        self::assertStringContainsString('Unmerged path "-h"', $this->git('diff', '--cached', '--ext-diff'));
    }

    public function testCompetingReplacementsKeepOursUnlessMarkersAreRequested(): void
    {
        $this->repository();
        foreach (
            [
                ["one two\n", "one\nred\n", "one\nblue\n"],
                ["one\ntwo\n", "one\n[two](a)\n", "one\n[two](b)\n"],
                ["one two\n", "one red\n", "one\n[two](b)\n"],
                ["> one\n> two\n", "> one\n> *red*\n", "> one\n> /blue/\n"],
                ["one *x* two\nthree\n", "one *x* [two](a)\nthree\n", "one\n*three*\n"],
                ["one *x* two\nthree\n", "one\n*three*\n", "one *x* [two](a)\nthree\n"],
            ] as [$base, $ours, $theirs]
        ) {
            $this->save($base, 'base');
            $this->save($ours);
            $this->save($theirs, 'other');
            $this->driver(1, 'merge', 'base', self::FILE, 'other');
            self::assertSame($ours, file_get_contents($this->directory . '/' . self::FILE));
            $this->driver(1, 'merge', '--markers', 'base', self::FILE, 'other');
            self::assertSame(
                "<<<<<<< ours\n{$ours}=======\n{$theirs}>>>>>>> theirs\n",
                file_get_contents($this->directory . '/' . self::FILE),
            );
        }
    }

    public function testIndependentEditsUseOnlyLocalLineAnchors(): void
    {
        $this->repository();
        foreach (
            [
                ["a\nb\nc\n\none two\n", "A\nb\nc\n\none\ntwo\n", "a\nb\nC\n\none three\n", "A\nb\nC\n\none three\n"],
                ["a\nb\nc\n", "A\nb\nc\n", "a\nb\n", "A\nb\n"],
                ["a\nb\n", "a\n", "A\nb\n", "A\n"],
                ["a\nb\n", "ab\n", "a\nB\n", "aB\n"],
                ["a\nb *x* c d\n", "A b *x* c\nd\n", "a\nb *x* c d more\n", "A b *x* c d more\n"],
                ["a\nb *x\ny*\n", "A\nb *X\ny*\n", "a\nB *x\nY*\n", "A\nB *X\nY*\n"],
                ["one\ntwo\n", "ONE\ntwo\n", "one\n[two](b)\n", "ONE\n[two](b)\n"],
            ] as [$base, $ours, $theirs, $expected]
        ) {
            $this->save($base, 'base');
            $this->save($ours);
            $this->save($theirs, 'other');
            $this->driver(0, 'merge', '--markers', 'base', self::FILE, 'other');
            self::assertSame($expected, file_get_contents($this->directory . '/' . self::FILE));
        }
    }
}
