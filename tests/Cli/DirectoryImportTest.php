<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use FilesystemIterator;
use MarkupCarve\Carve\Cli\Command;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class DirectoryImportTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/carve-dir-' . bin2hex(random_bytes(8));
        mkdir($this->root);
        mkdir($this->root . '/src');
    }

    protected function tearDown(): void
    {
        $walk = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($walk as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
    }

    /**
     * @return array{0: int, 1: string, 2: string}
     */
    private static function call(array $args): array
    {
        $in = fopen('php://memory', 'r+');
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        self::assertNotFalse($in);
        self::assertNotFalse($out);
        self::assertNotFalse($err);
        $status = Command::main(['import', ...$args], $in, $out, $err);
        rewind($out);
        rewind($err);
        $result = [$status, (string)stream_get_contents($out), (string)stream_get_contents($err)];
        fclose($in);
        fclose($out);
        fclose($err);

        return $result;
    }

    public function testDirectoryImportPrintsReadableCounts(): void
    {
        file_put_contents($this->root . '/src/a.md', "# A\n");
        [$status, $out, $err] = self::call([
            '--from', 'gfm', '--directory', $this->root . '/src', '--output', $this->root . '/dst',
        ]);
        self::assertSame(0, $status);
        self::assertSame('', $err);
        self::assertSame(
            '1 file(s) converted; 0 asset(s) copied; 0 file(s) need review; 0 entry(s) skipped. Report: '
                . $this->root . "/dst/migration-report.json\n",
            $out,
        );
    }

    public function testConvertsTreeRewritesLinksCopiesAssetsAndReports(): void
    {
        mkdir($this->root . '/src/sub');
        file_put_contents($this->root . '/src/a.md', "Hello\n\n[Next](sub/b.md)\n\n[Missing](missing.md)\n");
        file_put_contents($this->root . '/src/sub/b.md', "# Next\n");
        file_put_contents($this->root . '/src/sub/picture.png', 'asset bytes');
        [$status, $out, $err] = self::call([
            '--from', 'gfm', '--directory', $this->root . '/src', '--output', $this->root . '/dst',
        ]);
        self::assertSame(0, $status, $err);
        self::assertSame('', $err);
        self::assertStringContainsString('[Next](sub/b.crv)', (string)file_get_contents($this->root . '/dst/a.crv'));
        self::assertSame("= Next\n", file_get_contents($this->root . '/dst/sub/b.crv'));
        self::assertSame('asset bytes', file_get_contents($this->root . '/dst/sub/picture.png'));
        self::assertSame(
            '2 file(s) converted; 1 asset(s) copied; 1 file(s) need review; 0 entry(s) skipped. Report: '
                . $this->root . "/dst/migration-report.json\n",
            $out,
        );
        $report = json_decode((string)file_get_contents($this->root . '/dst/migration-report.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('gfm', $report['sourceFormat']);
        self::assertSame(['a.md'], $report['review']);
        self::assertSame('rewritten', $report['files'][0]['links'][0]['status']);
        self::assertSame('unresolved', $report['files'][0]['links'][1]['status']);
    }

    public function testChecksFragmentsAndRawHtmlLinks(): void
    {
        $source = "[Good](b.md#Next)\n\n[Bad](b.md#Absent)\n\n[Encoded](b%2Emd)\n\n"
            . "<a href=\"b.md\">raw</a>\n";
        file_put_contents($this->root . '/src/a.md', $source);
        file_put_contents($this->root . '/src/b.md', "# Next\n");
        [$status, , $err] = self::call([
            '--from', 'gfm', '--directory', $this->root . '/src', '--output', $this->root . '/dst',
        ]);
        self::assertSame(0, $status, $err);
        $report = json_decode((string)file_get_contents($this->root . '/dst/migration-report.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['a.md'], $report['review']);
        self::assertSame('rewritten', $report['files'][0]['links'][0]['status']);
        self::assertSame('fragment missing from target', $report['files'][0]['links'][1]['reason']);
        self::assertSame('encoded extension needs manual rewrite', $report['files'][0]['links'][2]['reason']);
        self::assertSame('raw HTML link needs manual rewrite', $report['files'][0]['links'][3]['reason']);
    }

    public function testRecasesHeadingFragmentAsLegacyMigrationDid(): void
    {
        file_put_contents($this->root . '/src/a.md', "[Next](b.md#next)\n");
        file_put_contents($this->root . '/src/b.md', "# Next\n");
        [$status, , $err] = self::call([
            '--from', 'gfm', '--directory', $this->root . '/src', '--output', $this->root . '/dst',
        ]);
        self::assertSame(0, $status, $err);
        self::assertSame("[Next](b.crv#Next)\n", file_get_contents($this->root . '/dst/a.crv'));
        $report = json_decode((string)file_get_contents($this->root . '/dst/migration-report.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([], $report['review']);
    }

    /**
     * @return array{string, array<mixed>} The converted `a.md` and the report.
     */
    private function importFolder(string ...$args): array
    {
        [$status, , $err] = self::call([
            '--from', 'gfm', '--directory', $this->root . '/src', '--output', $this->root . '/dst', ...$args,
        ]);
        self::assertSame(0, $status, $err);
        $report = json_decode((string)file_get_contents($this->root . '/dst/migration-report.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($report);

        return [(string)file_get_contents($this->root . '/dst/a.crv'), $report];
    }

    public function testKeepsNonAsciiCharactersOfARespelledFragment(): void
    {
        file_put_contents($this->root . '/src/a.md', "[a](b.md#über-uns) [b](b.md#a%C2%A0B)\n");
        file_put_contents($this->root . '/src/b.md', "# Über uns\n\n# a\u{A0}b\n");
        [$source] = $this->importFolder();
        self::assertSame("[a](b.crv#Über-uns) [b](b.crv#a%C2%A0b)\n", $source);
    }

    public function testReportsARespelledFragmentOfAnotherFile(): void
    {
        $input = "[a](b.md#intro) [b](b.md#Intro)\n\n> [c](b.md#%C3%BCber) [r] [r]\n\n[r]: b.md#INTRO\n";
        file_put_contents($this->root . '/src/a.md', $input);
        file_put_contents($this->root . '/src/b.md', "# Intro\n\n# Über\n");
        [$source, $report] = $this->importFolder('--report-losses', $this->root . '/losses.json');
        self::assertSame("[a](b.crv#Intro) [b](b.crv#Intro)\n\n> [c](b.crv#Über) [r] [r]\n\n[r]: b.crv#Intro\n", $source);
        $changes = [
            '0/children/0' => '#intro to #Intro',
            '1/children/0/children/0' => '#über to #Über',
            '2' => '#INTRO to #Intro',
        ];
        $expected = [];
        foreach ($changes as $path => $change) {
            $expected[] = [
                'code' => 'link-fragment-case-rewritten',
                'severity' => 'hint',
                'channel' => 'parse',
                'message' => 'Rewrote link fragment ' . $change . ', the one heading id it matches without regard to case.',
                'path' => '/children/' . $path,
            ];
        }
        $found = array_filter($report['files'][0]['diagnostics'], static fn (array $d): bool => $d['channel'] !== 'import-assessment');
        self::assertSame($expected, array_values($found));
        self::assertSame([], $report['review']);
        $losses = json_decode((string)file_get_contents($this->root . '/losses.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($expected, $losses['files'][0]['diagnostics']);
    }

    public function testFindsAHeadingBehindAnOpenCommentInAnotherFile(): void
    {
        file_put_contents($this->root . '/src/a.md', "[a](b.md#FOO) [b](b.md#Foo)\n");
        file_put_contents($this->root . '/src/b.md', "- <!-- x\n\n# Foo\n");
        [$source, $report] = $this->importFolder();
        self::assertSame("[a](b.crv#Foo) [b](b.crv#Foo)\n", $source);
        self::assertSame([], $report['review']);
    }

    /**
     * @return array<string, array{string, string, string}> The target file, the fragments and what they become.
     */
    public static function hiddenTargets(): array
    {
        $open = "- <!-- x\n\n";
        $fake = "<span id=\"fake\">x</span>\n\n";
        $foo = "<h1 id=\"foo\">foo</h1>\n\n";
        $inert = "<template>\n\n" . $fake . "<h1 id=\"raw\">x</h1>\n\n# Foo\n\n</template>\n\n";
        $anchor = "<a id=\"Foo\"></a>\n\n";
        $hidden = $open . "# foo\n\n<div>--></div>\n";
        $numbered = "<template>\n\n# Foo\n\n# Bar\n\n# Foo\n\n</template>\n";
        $closed = "# Foo\n\n" . $fake . "<div>--></div>\n\n<span id=\"live\">x</span>\n";

        return [
            'template' => [$inert, 'fake raw foo', '- - Foo'],
            'template behind an open comment' => [$open . $inert, 'fake raw foo', '- - Foo'],
            'open comment in a template' => ["<template>\n\n" . $open . $fake . "</template>\n\n# Foo\n", 'fake foo', '- Foo'],
            'comment that ends in a later block' => [$open . $closed, 'fake live foo', '- live Foo'],
            'raw heading behind an open comment' => [$open . $foo . "# Foo\n", 'FOO foo Foo', '- foo Foo'],
            'raw heading in front of an open comment' => [$foo . $open . "# Foo\n", 'FOO foo Foo', '- foo Foo'],
            'heading in front of an open comment' => ["# Foo\n\n" . $open . $foo . "# Bar\n", 'FOO foo Foo', '- foo Foo'],
            'template heading and an anchor' => [$anchor . "<template>\n\n# Foo\n\n</template>\n", 'foo Foo FOO', 'Foo Foo Foo'],
            'comment heading and an anchor' => [$anchor . $open . "# Foo\n\n<div>--></div>\n", 'foo Foo FOO', 'Foo Foo Foo'],
            'headings in and around a comment' => ["# Foo\n\n" . $hidden, 'foo Foo FOO', 'foo Foo -'],
            'anchor and hidden heading with one id' => ["# Foo\n\n<a id=\"foo\"></a>\n\n" . $hidden, 'foo Foo FOO', 'foo Foo -'],
            'headings in and around an open attribute' => ["# Foo\n\n<div title=\"\n\n# foo\n\n\"></div>\n", 'foo Foo FOO', 'foo Foo -'],
            'numbered heading in a template' => [$numbered, 'Foo-2 foo-2 foo', 'Foo-2 - Foo'],
            'raw HTML in a hidden heading' => ["<template>\n\n# Foo <font>2</font>\n\n</template>\n", 'foo-2 Foo-2', 'Foo-2 Foo-2'],
            'raw target behind an open comment without a heading' => ["# Bar\n\n" . $open . $fake, 'fake bar', '- Bar'],
        ];
    }

    /**
     * @param string $target
     * @param string $fragments
     * @param string $resolved A dash for a fragment that is unresolved.
     */
    #[DataProvider('hiddenTargets')]
    public function testResolvesOnlyTargetsThatRawHtmlDoesNotMakeInert(string $target, string $fragments, string $resolved): void
    {
        $links = array_map(static fn (string $id): string => "[a](b.md#$id)\n", explode(' ', $fragments));
        file_put_contents($this->root . '/src/a.md', implode("\n", $links));
        file_put_contents($this->root . '/src/b.md', $target);
        [$source] = $this->importFolder();
        $expected = [];
        foreach (explode(' ', $resolved) as $at => $id) {
            $expected[] = $id === '-' ? $links[$at] : "[a](b.crv#$id)\n";
        }
        self::assertSame(implode("\n", $expected), $source);
    }

    public function testNamesWhyAnUnusualDestinationIsUnresolved(): void
    {
        $source = "[a](../x.md) [b](#%zz) [c](<>) [d](%zz.md) [e](#%FF) [f][r] [g](sub/../../src/a.md)\n\n[r]: <>\n";
        file_put_contents($this->root . '/src/a.md', $source);
        [, $report] = $this->importFolder();
        self::assertSame([
            ['target' => '../x.md', 'status' => 'unresolved', 'reason' => 'outside source directory'],
            ['target' => '#%zz', 'status' => 'unresolved', 'reason' => 'invalid URL encoding'],
            ['target' => '%zz.md', 'status' => 'unresolved', 'reason' => 'invalid URL encoding'],
            ['target' => '#%FF', 'status' => 'unresolved', 'reason' => 'invalid URL encoding'],
            ['target' => 'sub/../../src/a.md', 'status' => 'unresolved', 'reason' => 'outside source directory'],
        ], $report['files'][0]['links']);
    }

    public function testChecksALinkWithoutAPathAgainstItsOwnFile(): void
    {
        $source = "# Home\n\n[a](#Home) [b](?q#Home) [c](#Absent) [d](a%2Emd#Home)\n\n<a href=\"#Home\">raw</a>\n";
        file_put_contents($this->root . '/src/a.md', $source);
        file_put_contents($this->root . '/src/b.md', "# Home\n\n[a](#Home)\n");
        [$status, $out, $err] = self::call([
            '--from', 'gfm', '--directory', $this->root . '/src', '--output', $this->root . '/dst',
        ]);
        self::assertSame(0, $status, $err);
        self::assertStringContainsString('1 file(s) need review', $out);
        $report = json_decode((string)file_get_contents($this->root . '/dst/migration-report.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['a.md'], $report['review']);
        self::assertSame([
            ['target' => '#Home', 'status' => 'valid'],
            ['target' => '?q#Home', 'status' => 'valid'],
            ['target' => '#Absent', 'status' => 'unresolved', 'reason' => 'fragment missing from target'],
            ['target' => 'a%2Emd#Home', 'status' => 'unresolved', 'reason' => 'encoded extension needs manual rewrite'],
            ['target' => '#Home', 'status' => 'valid'],
        ], $report['files'][0]['links']);
        self::assertSame([['target' => '#Home', 'status' => 'valid']], $report['files'][1]['links']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function referenceRoutes(): array
    {
        return ['gfm' => ['gfm']];
    }

    /**
     * carve#7258: the reference form stays, so its definition carries the rewritten destination.
     */
    #[DataProvider('referenceRoutes')]
    public function testRewritesAReferenceDefinition(string $from): void
    {
        file_put_contents($this->root . '/src/a.md', "[Next][n] [again][n]\n\n[n]: b.md#Next\n");
        file_put_contents($this->root . '/src/b.md', "# Next\n");
        [$status, , $err] = self::call([
            '--from', $from, '--directory', $this->root . '/src', '--output', $this->root . '/dst',
        ]);
        self::assertSame(0, $status, $err);
        self::assertSame("[Next][n] [again][n]\n\n[n]: b.crv#Next\n", file_get_contents($this->root . '/dst/a.crv'));
        $report = json_decode((string)file_get_contents($this->root . '/dst/migration-report.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([], $report['review']);
        self::assertCount(1, $report['files'][0]['links']);
        self::assertSame('rewritten', $report['files'][0]['links'][0]['status']);
    }

    public function testFragmentIdsComeFromHtmlElementsNotComments(): void
    {
        file_put_contents($this->root . '/src/a.md', "[Real](b.md#real)\n\n[Fake](b.md#fake)\n");
        file_put_contents($this->root . '/src/b.md', "<!-- id=\"fake\" -->\n\n<span id='real'>real</span>\n");
        [$status, , $err] = self::call([
            '--from', 'gfm', '--directory', $this->root . '/src', '--output', $this->root . '/dst',
        ]);
        self::assertSame(0, $status, $err);
        $report = json_decode((string)file_get_contents($this->root . '/dst/migration-report.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('rewritten', $report['files'][0]['links'][0]['status']);
        self::assertSame('fragment missing from target', $report['files'][0]['links'][1]['reason']);
    }

    public function testChecksRawHtmlSrcsetAndObjectData(): void
    {
        $source = "<img srcset=\"b.md 1x\">\n\n<object data=\"b.md\"></object>\n";
        file_put_contents($this->root . '/src/a.md', $source);
        file_put_contents($this->root . '/src/b.md', 'target');
        [$status, , $err] = self::call([
            '--from', 'gfm', '--directory', $this->root . '/src', '--output', $this->root . '/dst',
        ]);
        self::assertSame(0, $status, $err);
        $report = json_decode((string)file_get_contents($this->root . '/dst/migration-report.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['a.md'], $report['review']);
        self::assertSame('raw HTML link needs manual rewrite', $report['files'][0]['links'][0]['reason']);
        self::assertSame('raw HTML link needs manual rewrite', $report['files'][0]['links'][1]['reason']);
    }

    public function testIgnoresRawHtmlLinksInsideTemplate(): void
    {
        file_put_contents($this->root . '/src/a.md', "<template>\n<a href=\"missing.md\">x</a>\n</template>\n");
        [$status, , $err] = self::call([
            '--from', 'gfm', '--directory', $this->root . '/src', '--output', $this->root . '/dst',
        ]);
        self::assertSame(0, $status, $err);
        $report = json_decode((string)file_get_contents($this->root . '/dst/migration-report.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([], $report['files'][0]['links']);
    }

    public function testRefusesNestedTargetAndCaseCollision(): void
    {
        file_put_contents($this->root . '/src/A.md', 'one');
        file_put_contents($this->root . '/src/a.markdown', 'two');
        [$status] = self::call(['--from', 'gfm', '--directory', $this->root . '/src', '--output', $this->root . '/src/dst']);
        self::assertSame(2, $status);
        [$status, , $err] = self::call(['--from', 'gfm', '--directory', $this->root . '/src', '--output', $this->root . '/dst']);
        self::assertSame(2, $status);
        self::assertStringContainsString('same output', $err);
        self::assertDirectoryDoesNotExist($this->root . '/dst');
        [$status, , $err] = self::call([
            '--from', 'gfm', '--directory', $this->root . '/src', '--output', $this->root . '/src/missing/../dst',
        ]);
        self::assertSame(2, $status);
        self::assertStringContainsString('output', $err);
    }

    /**
     * @return array<string>
     */
    private function lossyTree(string $report): array
    {
        mkdir($this->root . '/src/sub');
        file_put_contents($this->root . '/src/a.md', "[a](b \"t\nu\")\n");
        file_put_contents($this->root . '/src/b.md', "fine\n");
        file_put_contents($this->root . '/src/sub/c.markdown', "![x](y \"q\nr\")\n");

        return ['--from', 'gfm', '--directory', $this->root . '/src/', '--output', $this->root . '/dst', '--report-losses', $report];
    }

    /**
     * @return string The report, from what an import of each file alone reports.
     */
    private function singleReports(): string
    {
        $files = [];
        foreach (['a.md', 'b.md', 'sub/c.markdown'] as $name) {
            $report = $this->root . '/' . basename($name) . '.json';
            [$status] = self::call(['--from', 'gfm', $this->root . '/src/' . $name, '--report-losses', $report]);
            self::assertSame(0, $status);
            $files[] = substr(rtrim((string)file_get_contents($report)), strlen('{"files":['), -2);
        }

        return '{"files":[' . implode(',', $files) . "]}\n";
    }

    public function testReportsTheLossesOfEveryFile(): void
    {
        $path = $this->root . '/losses.json';
        [$status, , $err] = self::call($this->lossyTree($path));
        self::assertSame(0, $status, $err);
        self::assertSame('', $err);
        $json = (string)file_get_contents($path);
        self::assertSame($this->singleReports(), $json);
        $report = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([1, 0, 1], array_map(static fn (array $file): int => count($file['diagnostics']), $report['files']));
        self::assertSame('import-whitespace-normalized', $report['files'][2]['diagnostics'][0]['code']);
    }

    public function testReportsTheLossesOnStandardError(): void
    {
        [$status, , $err] = self::call($this->lossyTree('-'));
        self::assertSame(0, $status);
        self::assertSame($this->singleReports(), $err);
    }

    /**
     * @return array<string, array<string>>
     */
    public static function unwritableReports(): array
    {
        return [
            'a missing directory' => ['%s/missing/losses.json'],
            'inside the output' => ['%s/dst/a.crv'],
            'inside the output, as a URI' => ['file://%s/dst/a.crv'],
            'an empty path' => [''],
        ];
    }

    #[DataProvider('unwritableReports')]
    public function testPublishesNothingWhenTheLossReportCannotBeWritten(string $path): void
    {
        $path = str_replace('%s', $this->root, $path);
        [$status, $out, $err] = self::call($this->lossyTree($path));
        self::assertSame(2, $status);
        self::assertSame('', $out);
        self::assertSame('carve[output-unwritable]: ' . $path . ": cannot be written\n", $err);
        self::assertSame(['.', '..', 'src'], scandir($this->root));
    }

    public function testFailsWhenStandardErrorTakesNoLossReport(): void
    {
        $args = $this->lossyTree('-');
        $in = fopen('php://memory', 'r');
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r');
        self::assertNotFalse($in);
        self::assertNotFalse($out);
        self::assertNotFalse($err);
        self::assertSame(2, @Command::main(['import', ...$args], $in, $out, $err));
    }
}
