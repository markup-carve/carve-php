<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Export\AnsiExporter;
use MarkupCarve\Carve\Export\Exports;
use MarkupCarve\Carve\Export\PlainTextExporter;
use MarkupCarve\Carve\Export\Typed\TypedExports;
use MarkupCarve\Carve\Export\Typed\TypedTextExport;
use MarkupCarve\Carve\Generated\Option\HeadingIds;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Options as EngineOptions;
use MarkupCarve\Carve\Test\Support\Corpus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;

final class TypedTextExportTest extends TestCase
{
    /**
     * Every clause case and example the readonly export takes writes the bytes of the engine export, which records
     * no loss for it.
     */
    public function testCorpusInputsMatchTheEngineExport(): void
    {
        $taken = 0;
        foreach (Corpus::clauseCases() + Corpus::examples() as $id => $case) {
            if (!is_string($case['input'] ?? null) || ($case['options'] ?? []) !== []) {
                continue;
            }
            try {
                $doc = Carve::parse($case['input']);
            } catch (Throwable) {
                continue;
            }
            foreach (['plain', 'ansi'] as $target) {
                $text = (new TypedTextExport(EngineOptions::from([]), $target === 'ansi'))->export($doc);
                if ($text === null) {
                    continue;
                }
                $taken++;
                $engine = Exports::run($target, TypedSources::internal($doc), []);
                self::assertSame($engine->output, $text, $target . ' ' . $id);
                self::assertSame([], $engine->diagnostics, $target . ' ' . $id);
            }
        }
        self::assertGreaterThan(3000, $taken);
    }

    /**
     * @return array<string, array{0: string, 1: \MarkupCarve\Carve\Generated\Options|null}>
     */
    public static function documents(): array
    {
        $doc = "# Title\n\nSome *strong* _em_ `code` [link](http://e.com) and \"quotes\" -- dash.\n\n## Next\n\n"
            . "> quoted\n> more\n\n- a\n- [x] done\n  1. inner\n\n```php \"t.php\"\n<?php\n```\n^ Code #: here\n\n***\n\n"
            . "| a | b |\n| 1 | 2 |\n\n:: term\n: description\n\n::: note \"Heads up\"\nbody[^n]\n:::\n\n[^n]: The note.\n";

        return [
            'defaults' => [$doc, null],
            'plain typography' => [$doc, new Options(smartTypography: false)],
            'max losses' => [$doc, new Options(maxLosses: 3)],
        ];
    }

    #[DataProvider('documents')]
    public function testThePublicExportersReadTheReadonlyNodes(string $source, ?Options $options): void
    {
        $doc = Carve::parse($source);
        $selected = $options?->toSelectedArray() ?? [];

        $plain = (new TypedExports())->text($doc, $options, false);
        $ansi = (new TypedExports())->text($doc, $options, true);

        self::assertNotNull($plain);
        self::assertNotNull($ansi);
        self::assertSame(Exports::run('plain', TypedSources::internal($doc), $selected)->output, $plain->output);
        self::assertSame(Exports::run('ansi', TypedSources::internal($doc), $selected)->output, $ansi->output);
        self::assertSame($plain->output, (new PlainTextExporter())->write($doc, $options));
        self::assertSame(
            Exports::run('ansi', TypedSources::internal($doc), $selected + ['useColors' => false])->output,
            (new AnsiExporter(false))->write($doc, $options),
        );
    }

    /**
     * A node the export records a loss for, or an option it does not read, keeps the engine path, with its losses and
     * errors.
     */
    public function testWhatTheReadonlyExportDoesNotWriteTakesTheEnginePath(): void
    {
        $raw = Carve::parse("```=html\n<b>x</b>\n```\n");

        self::assertNull((new TypedExports())->text($raw, null, false));
        self::assertSame(['raw-format-dropped'], (new PlainTextExporter())->export($raw)->codes());
        self::assertNull((new TypedExports())->text($raw, new Options(headingShift: 1), false));
        self::assertNotNull((new TypedExports())->text($raw, null, true));
    }

    /**
     * The export resolves a parse() result with the ids of its parse, so any heading id mode takes the readonly path.
     */
    public function testAnyHeadingIdModeTakesTheReadonlyPath(): void
    {
        foreach (HeadingIds::cases() as $mode) {
            $doc = Carve::parse("# Héllo\n\nSee </#Hello> and [Héllo][].\n", new Options(headingIds: $mode));

            $typed = (new TypedExports())->text($doc, null, false);

            self::assertNotNull($typed, $mode->value);
            self::assertSame(Exports::run('plain', TypedSources::internal($doc), [])->output, $typed->output, $mode->value);
        }
    }
}
