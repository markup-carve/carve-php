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

    /**
     * The report for a file with `$source` beside one with the heading "Über uns". C2-T-003 leaves the folder import open;
     * the entries are those of carve-js.
     *
     * @return array{sourceFormat: string, files: list<array{links: list<array<string, string>>}>}
     */
    private function reportOf(string $source): array
    {
        file_put_contents($this->root . '/src/a.md', $source);
        file_put_contents($this->root . '/src/b.md', "# \u{DC}ber uns\n");
        [$status] = self::call(['--from', 'gfm', '--directory', $this->root . '/src', '--output', $this->root . '/dst']);
        self::assertSame(0, $status);
        $report = json_decode((string)file_get_contents($this->root . '/dst/migration-report.json'), true);
        self::assertIsArray($report);

        /** @var array{sourceFormat: string, files: list<array{links: list<array<string, string>>}>} */
        return $report;
    }

    public function testReportsTheSourceFormat(): void
    {
        $report = $this->reportOf("[a](b.md)\n");
        self::assertSame('gfm', $report['sourceFormat']);
    }

    public function testReportsWhyADestinationIsUnresolved(): void
    {
        $report = $this->reportOf("[a](../x.md) [b](#%zz) [c](<>)\n");
        self::assertSame(
            ['outside source directory', 'invalid URL encoding'],
            array_column($report['files'][0]['links'], 'reason'),
        );
        self::assertCount(2, $report['files'][0]['links']);
    }

    public function testARespelledFragmentKeepsItsLetters(): void
    {
        $report = $this->reportOf("[d](b.md#\u{FC}ber-uns)\n");
        self::assertSame('rewritten', $report['files'][0]['links'][0]['status']);
        self::assertStringContainsString("[d](b.crv#\u{DC}ber-uns)", (string)file_get_contents($this->root . '/dst/a.crv'));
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
     * @return array<string, array{string, array<string, string|null>}>
     */
    public static function anchorTargets(): array
    {
        return [
            'two equal headings' => ["# X\n\n# X\n", ['x' => 'X', 'x-1' => 'X-2']],
            'three equal headings' => [
                "# Intro\n\n# Intro\n\n# Intro\n",
                ['intro' => 'Intro', 'intro-1' => 'Intro-2', 'intro-2' => 'Intro-3', 'intro-3' => null],
            ],
            'a heading `X-1` behind two headings `X`' => ["# X\n\n# X\n\n# X-1\n", ['x-1' => 'X-2', 'x-1-1' => 'X-1']],
            'a heading `X-1` between two headings `X`' => ["# X\n\n# X-1\n\n# X\n", ['x-1' => 'X-1', 'x-2' => 'X-2']],
            'headings that differ in case only' => ["# Foo\n\n# FOO\n", ['foo' => 'Foo', 'fOO' => null, 'foo-1' => 'FOO']],
            'non-ASCII text' => ["# Über uns\n\n# Über uns\n", ['über-uns' => 'Über-uns', '%C3%BCber-uns-1' => 'Über-uns-2']],
            'a raw HTML id' => ["# X\n\n# X\n\n<a id=\"x-1\"></a>\n", ['x-1' => 'x-1']],
            'a raw HTML heading' => ["# X\n\n# X\n\n<h2 id=\"x-1\">Raw</h2>\n", ['x-1' => 'x-1', 'raw' => null]],
            'an equal id of another heading' => ["# x\n\n# x\n\n# x\n", ['x' => 'x', 'x-1' => 'x-2', 'x-2' => 'x-3']],
            'a heading in a note' => ["[^1]: # X\n\nq[^1]\n\n# X\n", ['x' => 'X', 'x-1' => 'X-2']],
        ];
    }

    /**
     * carve#8832: a GitHub anchor names the same heading in its own file and from another file.
     *
     * @param string $target
     * @param array<string, string|null> $expected The id by fragment, or null where the link stays for review.
     */
    #[DataProvider('anchorTargets')]
    public function testResolvesGithubAnchorsInTheFileAndAcrossFiles(string $target, array $expected): void
    {
        $links = static fn (string $path): string => implode(' ', array_map(
            static fn (string $fragment): string => '[l](' . $path . '#' . $fragment . ')',
            array_keys($expected),
        )) . "\n";
        file_put_contents($this->root . '/src/a.md', $links('') . "\n" . $target);
        file_put_contents($this->root . '/src/b.md', $links('a.md'));
        file_put_contents($this->root . '/src/c.md', $links('a.md') . "\n" . $target);
        [$status, , $err] = self::call([
            '--from', 'gfm', '--directory', $this->root . '/src', '--output', $this->root . '/dst',
        ]);
        self::assertSame(0, $status, $err);
        $same = $across = [];
        foreach ($expected as $fragment => $id) {
            $same[] = '[l](#' . ($id ?? $fragment) . ')';
            $across[] = '[l](' . ($id === null ? 'a.md#' . $fragment : 'a.crv#' . $id) . ')';
        }
        $line = fn (string $file): string => explode("\n", (string)file_get_contents($this->root . '/dst/' . $file))[0];
        self::assertSame(implode(' ', $same), $line('a.crv'));
        self::assertSame(implode(' ', $across), $line('b.crv'));
        self::assertSame(implode(' ', $across), $line('c.crv'));
        $report = json_decode((string)file_get_contents($this->root . '/dst/migration-report.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(
            array_map(static fn (?string $id): string => $id === null ? 'unresolved' : 'rewritten', array_values($expected)),
            array_column($report['files'][1]['links'], 'status'),
        );
    }

    /**
     * carve#8832: the other ways to name a GitHub anchor, each written and reported once.
     */
    public function testResolvesAGithubAnchorInADefinitionAndAQueryAndLeavesRawHtmlForReview(): void
    {
        file_put_contents($this->root . '/src/a.md', "[q](?v#x-2) [s](a.md#x-2) [l](#x-1)\n\n# x\n\n# x\n\n# x\n");
        file_put_contents($this->root . '/src/b.md', "[d][r]\n\n[r]: a.md#x-1\n");
        file_put_contents($this->root . '/src/c.md', "<a href=\"a.md#x-1\">d</a>\n");
        [$status, , $err] = self::call([
            '--from', 'gfm', '--directory', $this->root . '/src', '--output', $this->root . '/dst',
        ]);
        self::assertSame(0, $status, $err);
        self::assertStringStartsWith("[q](?v#x-3) [s](a.crv#x-3) [l](#x-2)\n", (string)file_get_contents($this->root . '/dst/a.crv'));
        self::assertSame("[d][r]\n\n[r]: a.crv#x-2\n", file_get_contents($this->root . '/dst/b.crv'));
        $report = json_decode((string)file_get_contents($this->root . '/dst/migration-report.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([['target' => 'a.md#x-1', 'status' => 'rewritten']], $report['files'][1]['links']);
        self::assertSame(
            [['target' => 'a.md#x-1', 'status' => 'unresolved', 'reason' => 'raw HTML link needs manual rewrite']],
            $report['files'][2]['links'],
        );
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

    /**
     * C2-T-003 leaves the folder import open; the entries are those of carve-js.
     */
    public function testReportsAFragmentInsideTheFileAsItsSourceHasIt(): void
    {
        $source = "# Intro\n\n# Intro\n\n[a](#intro) **[b](#intro-1)** [c](#INTR%4f) [d](#Intro) [e][r]\n\n[r]: #intro-1\n";
        $report = $this->reportOf($source);

        self::assertSame(
            "= Intro\n\n= Intro\n\n[a](#Intro) *[b](#Intro-2)* [c](#Intro) [d](#Intro) [e][r]\n\n[r]: #Intro-2\n",
            file_get_contents($this->root . '/dst/a.crv'),
        );
        self::assertSame([
            ['target' => '#intro', 'status' => 'rewritten'],
            ['target' => '#intro-1', 'status' => 'rewritten'],
            ['target' => '#INTR%4f', 'status' => 'rewritten'],
            ['target' => '#Intro', 'status' => 'valid'],
            ['target' => '#intro-1', 'status' => 'rewritten'],
        ], $report['files'][0]['links']);
    }

    public function testReportsTheFragmentOfAnotherFileInAnotherCase(): void
    {
        file_put_contents($this->root . '/src/a.md', "x\n\n[a](b.md#INTRO) [b](b.md#Intro) ![c](b.md#intro-1)\n\n[d](#own)\n\n# Own\n");
        file_put_contents($this->root . '/src/b.md', "# Intro\n\n# Intro\n");
        self::assertSame(0, self::call([
            '--from', 'gfm', '--directory', $this->root . '/src', '--output', $this->root . '/dst',
        ])[0]);

        $report = json_decode((string)file_get_contents($this->root . '/dst/migration-report.json'), true);
        $entries = [];
        foreach ($report['files'][0]['diagnostics'] as $entry) {
            if ($entry['channel'] === 'parse') {
                $entries[] = [$entry['code'], $entry['severity'], $entry['path'], $entry['message']];
            }
        }
        $code = 'link-fragment-case-rewritten';
        $reason = ', the one heading id it matches without regard to case.';
        self::assertSame([
            [$code, 'hint', '/children/2/children/0', 'Rewrote link fragment #own to #Own' . $reason],
            [$code, 'hint', '/children/1/children/0', 'Rewrote link fragment #INTRO to #Intro' . $reason],
            [
                $code, 'hint', '/children/1/children/4',
                'Rewrote link fragment #intro-1 to #Intro-2, the id of the heading with that GitHub anchor.',
            ],
        ], $entries);
        self::assertSame([], $report['review'], 'A fragment that still names its heading needs no review.');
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
