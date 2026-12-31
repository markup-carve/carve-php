<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * C2-H-052: one line on standard error per run that escaped raw HTML, which names `--raw-html`.
 */
final class RawHtmlNote8872Test extends TestCase
{
    /**
     * @var string
     */
    private const NOTE = "carve: raw HTML escaped; pass --raw-html to allow it\n";

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/carve-raw-' . bin2hex(random_bytes(5));
        mkdir($this->dir);
        $files = [
            'block.crv' => "Text.\n\n``` =html\n<b>x</b>\n```\n\n``` =html\n<i>y</i>\n```\n",
            'inline.crv' => "Text `<b>`{=html} and `<i>`{=html}.\n",
            'none.crv' => "Text with `<b>` and `=html`.\n\n``` html\n<b>x</b>\n```\n",
            'other.crv' => "Text.\n\n``` =latex\n\\x\n```\n",
            'includes.crv' => "{{ block.crv }}\n",
            'heading.crv' => "# A `<b>`{=html}\n\n^[a note `<i>`{=html}]\n",
            'lossy.crv' => "[x](javascript:x) `<b>`{=html}\n",
        ];
        foreach ($files as $name => $text) {
            file_put_contents($this->dir . '/' . $name, $text);
        }
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), array_filter((array)glob($this->dir . '/*'), is_string(...)));
        rmdir($this->dir);
    }

    #[TestWith(['block.crv'])]
    #[TestWith(['inline.crv'])]
    #[TestWith(['includes.crv'])]
    #[TestWith(['heading.crv'])]
    #[TestWith(['render block.crv'])]
    #[TestWith(['render block.crv inline.crv block.crv none.crv'])]
    #[TestWith(['render includes.crv'])]
    #[TestWith(['render heading.crv'])]
    #[TestWith(['render --no-raw-html inline.crv'])]
    #[TestWith(['render --roundtrip inline.crv'])]
    #[TestWith(['render --source-lines block.crv'])]
    #[TestWith(['render --mode static block.crv'])]
    #[TestWith(['render --extensions ["carve.toc"] block.crv'])]
    #[TestWith(['render --extensions ["carve.cite"] block.crv'])]
    #[TestWith(['render --report-losses losses.json block.crv'])]
    #[TestWith(['render -o out.html block.crv'])]
    public function testARunThatEscapesRawHtmlSaysSoOnce(string $arguments): void
    {
        [$status, , $err] = $this->carve($arguments);

        self::assertSame([0, self::NOTE], [$status, $err]);
    }

    #[TestWith(['none.crv'])]
    #[TestWith(['render none.crv'])]
    #[TestWith(['render --raw-html block.crv inline.crv includes.crv'])]
    #[TestWith(['render --raw-html --source-lines heading.crv'])]
    #[TestWith(['ast block.crv'])]
    #[TestWith(['ast --view render block.crv'])]
    #[TestWith(['fmt block.crv'])]
    public function testAnyOtherRunWritesNoNote(string $arguments): void
    {
        [$status, , $err] = $this->carve($arguments);

        self::assertSame([0, ''], [$status, $err]);
    }

    public function testRawContentOfAnotherFormatIsALossWithoutTheNote(): void
    {
        [$status, , $err] = $this->carve('render other.crv');

        self::assertSame(0, $status);
        self::assertStringContainsString('raw-format-dropped', $err);
        self::assertStringNotContainsString('--raw-html', $err);
    }

    public function testStandardInputAndATreeAreNotedToo(): void
    {
        $source = (string)file_get_contents($this->dir . '/block.crv');
        [, $html, $err] = $this->carve('render', $source);
        self::assertSame(self::NOTE, $err);

        [, $tree] = $this->carve('ast', $source);
        self::assertSame([0, $html, self::NOTE], $this->carve('render --from-ast -', $tree));
    }

    public function testTheHtmlIsTheSameOnEachRoute(): void
    {
        self::assertSame($this->carve('block.crv'), $this->carve('render block.crv'));
    }

    /**
     * C2-T-039: a failure line stays first.
     */
    public function testAFailureStandsBeforeTheNote(): void
    {
        [$status, $out, $err] = $this->carve('render block.crv none-such.crv');

        self::assertSame(2, $status);
        self::assertStringContainsString('&lt;b&gt;', $out);
        self::assertSame("carve[input-unreadable]: none-such.crv: cannot be read\n" . self::NOTE, $err);
    }

    public function testARenderThatALossRefusesEscapesNothing(): void
    {
        [$status, $out, $err] = $this->carve('render --strict-losses lossy.crv');

        self::assertSame([1, ''], [$status, $out]);
        self::assertStringNotContainsString('--raw-html', $err);
    }

    /**
     * @return array{int, string, string}
     */
    private function carve(string $arguments, string $input = ''): array
    {
        $command = [PHP_BINARY, dirname(__DIR__, 2) . '/bin/carve', ...explode(' ', $arguments)];
        $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, $this->dir);
        self::assertIsResource($process);
        fwrite($pipes[0], $input);
        fclose($pipes[0]);
        $out = (string)stream_get_contents($pipes[1]);
        $err = (string)stream_get_contents($pipes[2]);

        return [proc_close($process), $out, $err];
    }
}
