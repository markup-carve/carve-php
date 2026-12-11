<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Cli\Command;
use MarkupCarve\Carve\Export\MarkdownExporter;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

/**
 * Ports carve-js#6032 (markup-carve/carve#7244): opt-in Markdown container carriers.
 */
final class MarkdownCarriers7244PortTest extends TestCase
{
    public function testWritesThe01AdmonitionCarrierAndPreservesTheDefaultOutput(): void
    {
        $source = "::: note\nBody.\n:::\n";

        self::assertSame("<!-- carve: ::: note -->\nBody.\n\n<!-- carve: ::: -->\n", self::markdown($source));
        self::assertSame([], self::codes($source, true));
        self::assertSame("Body.\n", (new MarkdownExporter())->export(Carve::parse($source))->output);
        self::assertSame($source, self::reimport($source));
        self::assertSame(
            "<aside class=\"admonition note\" aria-label=\"Note\">\n  <p>Body.</p>\n</aside>",
            Carve::render(Opts::doc(self::reimport($source))),
        );
    }

    public function testDerivesNestedAttributedAndSiblingFencesFromCanonicalSource(): void
    {
        $nested = "::: note\n:::: tip\nInner.\n::::\n\nAfter.\n:::\n";
        self::assertStringContainsString('<!-- carve: :::: tip -->', self::markdown($nested));
        self::assertSame(Carve::render(Opts::doc($nested)), Carve::render(Opts::doc(self::reimport($nested))));
        $attributed = "{#foo .custom}\n::: tip \"Head\" [Label]\nBody.\n:::\n";
        self::assertStringContainsString(
            "<!-- carve: {#foo .custom} -->\n<!-- carve: ::: tip \"Head\" [Label] -->",
            self::markdown($attributed),
        );
        self::assertSame($attributed, self::reimport($attributed));
        $siblings = "::: note\nOne.\n:::\n\n::: warning\nTwo.\n:::\n";
        self::assertSame(Carve::render(Opts::doc($siblings)), Carve::render(Opts::doc(self::reimport($siblings))));
        $shifted = "- Item.\n\n   ::: note\n   Body.\n   :::\n";
        self::assertSame(Carve::render(Opts::doc($shifted)), Carve::render(Opts::doc(self::reimport($shifted))));

        $mixed = "::: note\n::: wrapper\nInside.\n:::\n:::\n";
        $mixedExport = (new MarkdownExporter())->export(Carve::parse($mixed), Opts::of(['roundtrip' => true]));
        self::assertStringContainsString('<!-- carve: ::: note -->', $mixedExport->output);
        self::assertStringNotContainsString('<!-- carve: :::: wrapper -->', $mixedExport->output);
        self::assertContains('markdown-container-flattened', self::codes($mixed, true));
        self::assertStringStartsWith("::: note\n", Carve::importDocument($mixedExport->output, ...Opts::import(['from' => 'gfm']))->source);
        foreach (["::: |\nline\n:::", "::: figure\n![x](x.png)\n:::"] as $inner) {
            self::assertContains('markdown-container-flattened', self::codes("::: note\n{$inner}\n:::\n", true), $inner);
        }
    }

    public function testCarriesOtherColonFenceContainersWithoutChangingTheirVisibleFallback(): void
    {
        $wrapper = "::: wrapper\nx\n:::\n";
        self::assertSame("<!-- carve: ::: wrapper -->\nx\n\n<!-- carve: ::: -->\n", self::markdown($wrapper));
        self::assertContains('markdown-container-flattened', self::codes($wrapper, true));
        self::assertSame("<!-- carve: ::: | -->\nx\n\n<!-- carve: ::: -->\n", self::markdown("::: |\nx\n:::\n"));
        $figure = "::: figure\n![x](x.png)\n:::\n^ Figure #: G\n";
        self::assertSame(
            "<!-- carve: ::: figure -->\n![x](x.png)\n\n<!-- carve: ::: -->\n<!-- carve: ^ Figure #: G -->\n**Figure 1: G**\n",
            self::markdown($figure),
        );
        self::assertContains('markdown-caption-flattened', self::codes($figure, true));
        foreach (["{#x}\n::: |\nline\n:::\n", "{#x}\n::: figure\n![x](x.png)\n:::\n"] as $source) {
            self::assertContains('markdown-attributes-dropped', self::codes($source, true), $source);
        }
        foreach ([false, true] as $roundtrip) {
            self::assertContains('markdown-attributes-dropped', self::codes("{#x}\n- item\n", $roundtrip));
        }
    }

    public function testEscapesACommentCloserInACarriedLine(): void
    {
        self::assertSame(
            "<!-- carve: ::: note \"a --\\> b\" -->\n**a → b**\n\nBody.\n\n<!-- carve: ::: -->\n",
            self::markdown("::: note \"a --> b\"\nBody.\n:::\n"),
        );
    }

    public function testRefusesANonBooleanRoundtrip(): void
    {
        $this->expectException(CarveOptionError::class);
        (new MarkdownExporter())->export(Carve::parse("x\n"), Opts::of(['roundtrip' => 'yes']));
    }

    public function testCarries1000VariedAdmonitionsThroughGfmImport(): void
    {
        $checked = 0;
        foreach (['note', 'tip', 'warning', 'danger', 'info', 'success', 'example', 'quote'] as $kind) {
            for ($index = 0; $index < 125; $index++) {
                $source = "::: {$kind}\nBody {$index}.\n:::\n";
                self::assertSame("<!-- carve: ::: {$kind} -->\nBody {$index}.\n\n<!-- carve: ::: -->\n", self::markdown($source), $source);
                self::assertSame($source, self::reimport($source), $source);
                $checked++;
            }
        }
        self::assertSame(1000, $checked);
    }

    public function testTheCliPassesRoundtripToTheMarkdownExport(): void
    {
        $source = "::: note\nBody.\n:::\n";

        self::assertSame(
            [0, "<!-- carve: ::: note -->\nBody.\n\n<!-- carve: ::: -->\n"],
            self::cli(['render', '--to', 'markdown', '--roundtrip'], $source),
        );
        self::assertSame([0, "Body.\n"], self::cli(['render', '--to', 'markdown'], $source));
    }

    private static function markdown(string $source): string
    {
        return (new MarkdownExporter())->export(Carve::parse($source), Opts::of(['roundtrip' => true]))->output;
    }

    private static function reimport(string $source): string
    {
        return Carve::importDocument(self::markdown($source), ...Opts::import(['from' => 'gfm']))->source;
    }

    /**
     * @param string $source
     * @param bool $roundtrip
     *
     * @return array<string>
     */
    private static function codes(string $source, bool $roundtrip): array
    {
        $result = (new MarkdownExporter())->export(Carve::parse($source), Opts::of(['roundtrip' => $roundtrip]));

        return array_map(static fn ($entry): string => $entry->code->value, $result->diagnostics);
    }

    /**
     * @param array<string> $args
     * @param string $source
     *
     * @return array{0: int, 1: string}
     */
    private static function cli(array $args, string $source): array
    {
        $in = fopen('php://memory', 'r+');
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        self::assertNotFalse($in);
        self::assertNotFalse($out);
        self::assertNotFalse($err);
        fwrite($in, $source);
        rewind($in);
        $status = Command::main([...$args, '-'], $in, $out, $err);
        rewind($out);

        return [$status, (string)stream_get_contents($out)];
    }
}
