<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Cli\Command;
use MarkupCarve\Carve\Import\HtmlImporter;
use PHPUnit\Framework\TestCase;

final class ImportAbbreviationI02Test extends TestCase
{
    /**
     * @param array<string> $args
     * @param string $html
     *
     * @return array{int, string, string}
     */
    private static function cli(array $args, string $html): array
    {
        $in = fopen('php://memory', 'r+');
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        self::assertNotFalse($in);
        self::assertNotFalse($out);
        self::assertNotFalse($err);
        fwrite($in, $html);
        rewind($in);
        $status = Command::main(['import', '--from', 'html', ...$args], $in, $out, $err);
        rewind($out);
        rewind($err);

        return [$status, (string)stream_get_contents($out), (string)stream_get_contents($err)];
    }

    public function testAbbreviationDefinitionReportsChangedText(): void
    {
        $html = '<template data-carve-abbreviations>*[A]: Able</template><p>A b</p>';
        $result = HtmlImporter::import($html);
        $lost = array_values(array_filter($result->diagnostics, static fn ($d): bool => $d->code->value === 'field-unspellable'));
        self::assertCount(1, $lost);
        self::assertSame('/children/1/children/0/value', $lost[0]->path);
        // C2-T-034 (carve#7524): the loss is reported and the nearest source is written.
        [$status, $out, $err] = self::cli([], $html);
        self::assertSame(0, $status);
        self::assertSame($result->source, $out);
        self::assertStringContainsString('warning field-unspellable', $err);
        self::assertStringNotContainsString('carve[', $err);
    }

    public function testRepeatedTermDrawsOneLossForItsTextField(): void
    {
        $result = HtmlImporter::import('<template data-carve-abbreviations>*[A]: Able</template><p>A A</p>');
        $lost = array_values(array_filter($result->diagnostics, static fn ($d): bool => $d->code->value === 'field-unspellable'));
        self::assertCount(1, $lost);
        self::assertSame('/children/1/children/0/value', $lost[0]->path);
    }

    public function testTermDoesNotSpanAnInlineElement(): void
    {
        $html = '<template data-carve-abbreviations>*[AB]: Able</template><p>A<em>B</em></p>';
        $result = HtmlImporter::import($html);
        self::assertNotContains('field-unspellable', $result->codes());
        [$status, , $err] = self::cli([], $html);
        self::assertSame(0, $status, $err);
    }

    public function testAdjacentTextDoesNotEraseImportedAbbreviationWithoutLoss(): void
    {
        $html = "<template data-carve-abbreviations>*[A]: Able\n\n*[B]: Bee</template>"
            . '<p>A<abbr title="Bee">B</abbr></p>';
        $result = HtmlImporter::import($html);
        $lost = array_values(array_filter($result->diagnostics, static fn ($d): bool => $d->code->value === 'structure-unspellable'));
        self::assertCount(1, $lost);
        self::assertSame('/children/2/children/1', $lost[0]->path);
        [$status, $out, $err] = self::cli([], $html);
        self::assertSame(0, $status);
        self::assertSame($result->source, $out);
        self::assertStringContainsString('warning structure-unspellable', $err);
        self::assertStringNotContainsString('carve[', $err);
    }
}
