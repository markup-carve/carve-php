<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Cli\Command;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class BatchPortTest extends TestCase
{
    /**
     * @param array<string> $args
     * @param string $input
     *
     * @return array{int, string, string}
     */
    private static function callCommand(array $args, string $input = ''): array
    {
        $in = fopen('php://memory', 'r+');
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        self::assertNotFalse($in);
        self::assertNotFalse($out);
        self::assertNotFalse($err);
        fwrite($in, $input);
        rewind($in);
        $status = Command::main($args, $in, $out, $err);
        rewind($out);
        rewind($err);

        return [$status, (string)stream_get_contents($out), (string)stream_get_contents($err)];
    }

    public function testFixUsesCatalogAndLeavesConflictingRanges(): void
    {
        $notes = "<stdin>: fixed markdown-strong-double-star 1\n"
            . "<stdin>: fixed markdown-strikethrough-double-tilde 1\n";
        $this->assertSame([0, "a *b* {~c~}\n\n+ x\n", $notes], self::callCommand(['fix'], "a **b** ~~c~~\n\n+ x\n"));
        [$status, $source] = self::callCommand(['lint', '--fix', '--upgrade', '--rules', '{"djot-subscript-tilde":"on"}'], "a ~s~ b\n");
        $this->assertSame(1, $status);
        $this->assertSame("a ~s~ b\n", $source);
        $args = ['fix', '--upgrade', '--rules', '{"djot-subscript-tilde":"off"}'];
        $this->assertSame("a {~s~} b\n", self::callCommand($args, "a ~s~ b\n")[1]);
        $this->assertSame("text\n+ item\n", self::callCommand(['fix'], "text\n+ item\n")[1]);
    }

    public function testFlattenExpandsAndReportsUnresolved(): void
    {
        $dir = sys_get_temp_dir() . '/carve-batch-' . bin2hex(random_bytes(5));
        mkdir($dir);
        file_put_contents($dir . '/a.crv', "{{ b.crv }}\n\nend\n");
        file_put_contents($dir . '/b.crv', "= B\n\nbody\n");
        try {
            $this->assertSame([0, "= B\n\nbody\n\nend\n", ''], self::callCommand(['flatten', $dir . '/a.crv']));
            file_put_contents($dir . '/a.crv', "{{ missing.crv }}\n");
            [$status, $output, $error] = self::callCommand(['flatten', $dir . '/a.crv']);
            $this->assertSame(1, $status);
            $this->assertSame('', $output);
            $this->assertStringStartsWith('carve[include-unresolved]:', $error);
            $this->assertStringContainsString('include-not-found', $error);
        } finally {
            unlink($dir . '/a.crv');
            unlink($dir . '/b.crv');
            rmdir($dir);
        }
    }

    public function testStrictRenderAndContainerRules(): void
    {
        [$status, $html, $error] = self::callCommand(['render', '--strict'], "[a](javascript:x)\n");
        $this->assertSame(1, $status);
        $this->assertSame("<p><a href=\"\">a</a></p>\n", $html);
        $this->assertStringContainsString('<stdin>:1:5: error destination-denied', $error);
        $this->assertSame(
            "<blockquote>\n  <blockquote><p>after</p></blockquote>\n</blockquote>",
            Carve::render("> > %%%\n> > hidden\n> %%%\n> > after\n"),
        );
        $entries = Carve::lint("> + x\n", Opts::of(['rules' => ['djot-plus-bullet' => 'on']]));
        $plus = array_values(array_filter($entries, static fn ($entry): bool => $entry->code->value === 'djot-plus-bullet'));
        $this->assertCount(1, $plus);
        $this->assertSame(2, $plus[0]->range?->startOffset);
    }

    public function testOutputCollectsAllFilesAndNonHtmlTargets(): void
    {
        $dir = sys_get_temp_dir() . '/carve-output-' . bin2hex(random_bytes(5));
        mkdir($dir);
        $one = $dir . '/one.crv';
        $two = $dir . '/two.crv';
        $product = $dir . '/out.html';
        file_put_contents($one, "one\n");
        file_put_contents($two, "two\n");
        try {
            $this->assertSame([0, '', ''], self::callCommand(['render', '-o', $product, $one, $two]));
            $this->assertSame("<p>one</p>\n<p>two</p>\n", file_get_contents($product));
            $this->assertSame([0, '', ''], self::callCommand(['render', '--to', 'plain', '-o', $product, $one]));
            $this->assertSame("one\n", file_get_contents($product));
        } finally {
            unlink($one);
            unlink($two);
            unlink($product);
            rmdir($dir);
        }
    }

    /**
     * C2-T-053: the output may be an input, which is read first. A run leaves one that it has no result for.
     */
    public function testOutputThatIsAnInputIsReadBeforeItIsWritten(): void
    {
        $dir = sys_get_temp_dir() . '/carve-output-' . bin2hex(random_bytes(5));
        mkdir($dir);
        [$a, $z, $link, $other] = [$dir . '/a.crv', $dir . '/z.crv', $dir . '/link.crv', $dir . '/out.crv'];
        file_put_contents($a, "a\n");
        symlink($z, $link);
        $missing = $dir . '/missing.crv';
        $runs = [
            [$z, [$a, $z], 0, "a\nz\n"],
            [$z, [$a, $missing, $z], 2, "z\n"],
            [$link, [$a, $missing, $dir . '/./z.crv'], 2, "z\n"],
            [$z, [$z, $missing, $z], 2, "z\n"],
            [$z, [$a, $z, $missing], 2, "a\nz\n"],
            [$other, [$a, $missing, $z], 2, "a\n"],
        ];
        try {
            file_put_contents($other, "[x](javascript:x)\n");
            $this->assertSame(1, self::callCommand(['render', '--strict-losses', '-o', $other, $a, $other])[0]);
            $this->assertSame("[x](javascript:x)\n", file_get_contents($other));
            file_put_contents($other, "{{ missing.crv }}\n");
            $this->assertSame(1, self::callCommand(['flatten', '-o', $other, $a, $other])[0]);
            $this->assertSame("{{ missing.crv }}\n", file_get_contents($other));
            file_put_contents($other, '');
            $this->assertSame(0, self::callCommand(['fmt', '-o', $other, $a, $other])[0]);
            $this->assertSame("a\n\n", file_get_contents($other));
            $this->assertSame(2, self::callCommand(['fmt', '-o', $missing, $a, $missing])[0]);
            $this->assertFileDoesNotExist($missing);
            [, , $error] = self::callCommand(['fmt', '-o', $dir . '/no-out/z', $a, $dir . '/no-in/z']);
            $this->assertStringContainsString('carve[output-unwritable]', $error);
            foreach ($runs as [$output, $inputs, $status, $text]) {
                file_put_contents($z, "z\n");
                file_put_contents($other, "keep\n");
                $this->assertSame($status, self::callCommand(['fmt', '-o', $output, ...$inputs])[0]);
                $this->assertSame($text, file_get_contents($output));
            }
        } finally {
            array_map(unlink(...), [$a, $link, $z, $other]);
            rmdir($dir);
        }
    }

    public function testAFailedTemporaryFileLeavesTheInput(): void
    {
        $input = sys_get_temp_dir() . '/carve-output-' . bin2hex(random_bytes(5)) . '.crv';
        $text = "```\n" . str_repeat("text\n", 450_000) . "```\n";
        file_put_contents($input, $text);
        $settings = ['-d', 'pcov.enabled=0', '-d', 'memory_limit=-1', '-d', 'sys_temp_dir=' . $input . '-no-directory'];
        $command = [PHP_BINARY, ...$settings, dirname(__DIR__, 2) . '/bin/carve', 'fmt', '-o', $input, $input];
        try {
            $process = proc_open($command, [1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']], $pipes);
            $this->assertIsResource($process);
            $error = (string)stream_get_contents($pipes[2]);
            $this->assertSame(2, proc_close($process), $error);
            $this->assertStringContainsString('carve[output-unwritable]', $error);
            $this->assertSame(md5($text), md5_file($input));
        } finally {
            unlink($input);
        }
    }

    public function testFixWriteReportsRemainingFindingsOnStdout(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'carve-fix-');
        self::assertNotFalse($file);
        file_put_contents($file, "a ~s~ b\n");
        try {
            [$status, $out, $err] = self::callCommand(['fix', '--write', '--upgrade', '--rules', '{"djot-subscript-tilde":"on"}', $file]);
            $this->assertSame(1, $status);
            $this->assertStringContainsString('deprecated-bare-strike', $out);
            $this->assertSame('', $err);
            $this->assertSame("a ~s~ b\n", file_get_contents($file));
        } finally {
            unlink($file);
        }
    }
}
