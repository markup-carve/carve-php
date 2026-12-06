<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Export\Exports;
use MarkupCarve\Carve\Export\MarkdownExporter;
use MarkupCarve\Carve\Export\Typed\TypedExports;
use MarkupCarve\Carve\Export\Typed\TypedMarkdownExport;
use MarkupCarve\Carve\Generated\Option\HeadingIds;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Options as EngineOptions;
use MarkupCarve\Carve\Test\Support\Corpus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;

final class TypedMarkdownExportTest extends TestCase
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
            $markdown = (new TypedMarkdownExport(EngineOptions::from([])))->export($doc);
            if ($markdown === null) {
                continue;
            }
            $taken++;
            $engine = Exports::run('markdown', TypedSources::internal($doc), []);
            self::assertSame($engine->output, $markdown, (string)$id);
            self::assertSame([], $engine->diagnostics, (string)$id);
        }
        self::assertGreaterThan(1500, $taken);
    }

    /**
     * @return array<string, array{0: string, 1: \MarkupCarve\Carve\Generated\Options|null}>
     */
    public static function documents(): array
    {
        $doc = "---\ntitle: x\n---\n# Title\n\nSome *strong* _em_ `code` [link](http://e.com \"t\") and \"quotes\" -- dash, snake_case_name"
            . " and _a_b_ www.example.com a@b.co.\n\n## Next\n\n> quoted\n> more\n\n- a\n- [x] done\n  1. inner\n\n"
            . "```php \"t.php\"\n<?php\n```\n\n***\n\n| a | b |\n| 1 | 2 |\n\n:: term\n: description\n\n::: note \"Heads up\"\n"
            . "body[^n] and ^[inline note] {=mark=} {+ins+} H{~2~}O </#title>\n:::\n\n| line one\n|   two  spaced\n\n"
            . "[ref]: http://r.example \"R\"\n\nSee [r][ref] and ![alt](i.png).\n\n[^n]: The note.\n";

        return [
            'defaults' => [$doc, null],
            'plain typography' => [$doc, new Options(smartTypography: false)],
            'max losses' => [$doc, new Options(maxLosses: 3)],
        ];
    }

    #[DataProvider('documents')]
    public function testThePublicExporterReadsTheReadonlyNodes(string $source, ?Options $options): void
    {
        $doc = Carve::parse($source);
        $selected = $options?->toSelectedArray() ?? [];

        $markdown = (new TypedExports())->markdown($doc, $options);

        self::assertNotNull($markdown);
        self::assertSame(Exports::run('markdown', TypedSources::internal($doc), $selected)->output, $markdown->output);
        self::assertSame($markdown->output, (new MarkdownExporter())->write($doc, $options));
        self::assertSame($markdown->output, Carve::writeTo('markdown', $doc, $options));
    }

    /**
     * A node the export records a loss for, an option it does not read, or another heading id mode keeps the engine
     * path, with its losses.
     */
    public function testWhatTheReadonlyExportDoesNotWriteTakesTheEnginePath(): void
    {
        $raw = Carve::parse("```=html\n<b>x</b>\n```\n");
        $attributed = Carve::parse("{#intro}\nA paragraph.\n");
        $ascii = Carve::parse("# Héllo\n\nSee </#Hello>.\n", new Options(headingIds: HeadingIds::Ascii));
        $plain = Carve::parse("Just text.\n");

        self::assertNull((new TypedExports())->markdown($raw, null));
        self::assertSame(['raw-html-escaped'], (new MarkdownExporter())->export($raw)->codes());
        self::assertNull((new TypedExports())->markdown($attributed, null));
        self::assertSame(['markdown-attributes-dropped'], (new MarkdownExporter())->export($attributed)->codes());
        self::assertNull((new TypedExports())->markdown($ascii, null));
        self::assertNull((new TypedExports())->markdown($plain, new Options(headingShift: 1)));
        self::assertNotNull((new TypedExports())->markdown($plain, null));
    }
}
