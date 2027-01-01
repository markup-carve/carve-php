<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\DiagnosticCode;
use MarkupCarve\Carve\Include\IncludeFailure;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#9041: the blocks of an expanded include do not count for the run of a container around it, in the written
 * source and in a recorded `source.body` (C2-N-080, C2-N-081, C2-W-039, C2-X-026).
 */
final class IncludedDivRun9041Test extends TestCase
{
    /**
     * @var string
     */
    private const TABS = ":::: tabs\n::: tab \"A\"\n{{ c.crv }}\n:::\n::::\n";

    /**
     * @var array<string, string>
     */
    private const FILES = [
        'c.crv' => "::: a\nx\n:::\n",
        'deep.crv' => "::::: a\n:::: b\n::: c\nx\n:::\n::::\n:::::\n",
        'code.crv' => "`````\n````\n```\n````\n`````\n",
        'outer.crv' => "::: o\n{{ c.crv }}\n:::\n",
    ];

    /**
     * @return array<string, array{string}>
     */
    public static function sources(): array
    {
        return [
            'tabs' => [self::TABS],
            'tabs around deep divs' => [str_replace('c.crv', 'deep.crv', self::TABS)],
            'tabs around a code block' => [str_replace('c.crv', 'code.crv', self::TABS)],
            'details' => ["::: details \"T\"\n{{ c.crv }}\n:::\n"],
            'details with a marked title' => ["::: details \"The *T*\"\n{{ c.crv }}\n:::\n"],
            'list table' => ["::: list-table\n- - a\n  - {{ c.crv }}\n:::\n"],
            'div' => ["::: a\n{{ c.crv }}\n:::\n"],
            'div around deep divs' => ["::: a\n{{ deep.crv }}\n:::\n"],
            'div around a code block' => ["::: a\n{{ code.crv }}\n:::\n"],
            'div around a nested include' => ["::: a\n{{ outer.crv }}\n:::\n"],
            'div in a div' => [":::: a\n::: b\n{{ deep.crv }}\n:::\n::::\n"],
            'admonition' => ["::: note \"T\"\n{{ c.crv }}\n:::\n"],
            'quote in a div' => ["::: a\n> {{ c.crv }}\n:::\n"],
            'item in a div' => ["::: a\n- {{ c.crv }}\n:::\n"],
            'description in a div' => ["::: a\n:: t\n: {{ c.crv }}\n:::\n"],
            'include beside a div' => [":::: a\n{{ deep.crv }}\n\n::: b\ny\n:::\n::::\n"],
        ];
    }

    #[DataProvider('sources')]
    public function testTheExpandedTreeIsWrittenAsItsSource(string $source): void
    {
        foreach ([[], Opts::standard('carve.tabs', 'carve.details', 'carve.listTable')] as $extensions) {
            $expanded = self::parse($source, $extensions, true);
            $options = new Options(extensions: $extensions);
            foreach ([new Options(), $options] as $writer) {
                $result = Carve::writeWithDiagnostics($expanded, $writer);
                self::assertSame($source, $result->source);
                self::assertSame([], $result->diagnostics);
            }
            self::assertSame(self::bodies(self::parse($source, $extensions, false)), self::bodies($expanded));
        }
    }

    public function testTheRecordedBodyIsTheCanonicalOne(): void
    {
        $tree = self::parse(self::TABS, Opts::standard('carve.tabs'), true);

        self::assertSame("::: tab \"A\"\n{{ c.crv }}\n:::\n", self::bodies($tree)[0] ?? null);
    }

    public function testAStoredBodyWithTheLongerRunIsStillRefused(): void
    {
        $json = Carve::encodeTree(self::parse(self::TABS, Opts::standard('carve.tabs'), true));
        $body = (string)json_encode("::: tab \"A\"\n{{ c.crv }}\n:::\n", JSON_UNESCAPED_SLASHES);
        self::assertSame(1, substr_count($json, $body));
        $stored = str_replace($body, (string)json_encode(":::: tab \"A\"\n{{ c.crv }}\n::::\n", JSON_UNESCAPED_SLASHES), $json);

        $result = Carve::writeWithDiagnostics(Carve::decodeTree($stored));
        self::assertSame([DiagnosticCode::StructureUnspellable->value], array_map(
            static fn (Diagnostic $loss): string => $loss->code->value,
            $result->diagnostics,
        ));
    }

    public function testAQuoteFenceTakesNoLongerRun(): void
    {
        $source = ":::: a\n::: >\n{{ deep.crv }}\n:::\n::::\n";
        $result = Carve::parseWithLayout($source, self::options([], true));

        self::assertSame($source, Carve::write($result->tree, null, $result->layout));
    }

    /**
     * @param string $source
     * @param list<\MarkupCarve\Carve\Extension\ExtensionDefinition|\MarkupCarve\Carve\Extension\Name> $extensions
     * @param bool $expand
     */
    private static function parse(string $source, array $extensions, bool $expand): Document
    {
        return Carve::parse($source, self::options($extensions, $expand));
    }

    /**
     * @param list<\MarkupCarve\Carve\Extension\ExtensionDefinition|\MarkupCarve\Carve\Extension\Name> $extensions
     * @param bool $expand
     */
    private static function options(array $extensions, bool $expand): Options
    {
        $includes = new Includes(static fn (IncludeRequest $request): IncludeResponse => isset(self::FILES[$request->path])
            ? new IncludeResponse(self::FILES[$request->path], $request->path)
            : new IncludeResponse(failure: IncludeFailure::NotFound));

        return new Options(extensions: $extensions, includes: $expand ? $includes : null);
    }

    /**
     * @return list<string>
     */
    private static function bodies(Node $tree): array
    {
        $bodies = [];
        foreach ((new NodeWalker($tree))->walk() as $node) {
            if ($node instanceof BlockExtension && $node->source !== null && $node->pos?->file === null) {
                $bodies[] = $node->source->body;
            }
        }

        return $bodies;
    }
}
