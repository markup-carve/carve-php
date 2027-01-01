<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Diagnostics\IncludeSite;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Export\MarkdownExporter;
use MarkupCarve\Carve\Extension\DocumentTransform;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Snippet\Expander;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * C2-T-020, C2-N-063: every render loss of included content names the include sites that lead to its file.
 */
final class LossIncludeChain7871Test extends TestCase
{
    /**
     * @return iterable<string, array{0: string, 1: string, 2: int, 3: array<string, mixed>, 4?: array<string, int>}>
     */
    public static function losses(): iterable
    {
        $details = ['extensions' => ['carve.details']];
        $image = ['extensions' => ['carve.imgFence.img']];
        $drop = '[t]{data-carve-raw=x}';

        yield 'raw block' => ['raw-format-dropped', "x\n\n```=latex\nq\n```\n", 3, []];
        yield 'raw inline' => ['raw-format-dropped', "x\n\ny `q`{=latex}\n", 5, []];
        yield 'attribute' => ['carrier-attribute-dropped', "x\n\ny {$drop}\n", 9, []];
        yield 'attribute in a container' => ['carrier-attribute-dropped', "::: details\ny {$drop}\n:::\n", 18, $details];
        yield 'attribute of a container under a profile' => [
            'carrier-attribute-dropped',
            "x\n\n{data-carve-raw=x}\n::: details\ny\n:::\n",
            4,
            $details + ['profile' => 'article'],
        ];

        yield 'destination' => ['destination-denied', "x\n\n[l](javascript:x)\n", 7, []];
        yield 'fallback' => ['extension-fallback-rendered', "x\n\n```img\nq\n```\n", 3, $image];
        yield 'failed renderer' => [
            'extension-renderer-failed', "x\n\n```img\nq\n```\n", 3, $image + [
                'renderers' => ['carve.imgFence.img' => static fn () => throw new RuntimeException('x')],
            ],
        ];

        yield 'heading shift' => ['heading-shift-above-6', "x\n\n###### h\n", 3, ['headingShift' => 1]];
        yield 'profile' => ['profile-construct-degraded', "x\n\n```=html\nq\n```\n", 3, ['profile' => 'article']];
        yield 'unresolved include' => ['include-unresolved', "x\n\n{{ gone.crv }}\n", 3, []];
        yield 'unresolved snippet' => ['snippet-unresolved', "x\n\n{{ \$gone }}\n", 3, []];
        yield 'snippet cycle' => ['snippet-cycle', "{\$v}: a {{ \$v }}\n\n{{ \$v }}\n", 8, []];
        yield 'snippet depth' => [
            'snippet-depth', "{\$v}: a {{ \$w }}\n\n{\$w}: b\n\n{{ \$v }}\n", 8, [], ['snippetDepth' => 1],
        ];

        yield 'snippet budget' => ['snippet-node-budget', "{\$v}: a *b* c\n\n{{ \$v }}\n", 15, [], ['snippetNodes' => 1]];
        yield 'derived text' => [
            'derived-text-budget', "{#h}\n= ABC\n\n</#h> </#h> </#h>\n", 18, [], ['derivedTextBytes' => 3],
        ];
    }

    /**
     * @param string $code
     * @param string $source
     * @param int $start
     * @param array<string, mixed> $options
     * @param array<string, int>|null $limits
     */
    #[DataProvider('losses')]
    public function testALossNamesTheIncludeSites(
        string $code,
        string $source,
        int $start,
        array $options,
        ?array $limits = null,
    ): void {
        $files = ['b.crv' => $source, 'a.crv' => "in\n\n{{ b.crv }}\n"];
        $includes = static fn (array $request): ?array => isset($files[$request['path']])
            ? ['text' => $files[$request['path']], 'id' => $request['path']]
            : null;
        [$given, $host] = Opts::render($options + ['includes' => ['resolver' => $includes]]);
        $chains = [
            "top\n\n{{ b.crv }}\n" => [[null, 5, 16]],
            "top\n\n{{ a.crv }}\n" => [[null, 5, 16], ['a.crv', 4, 15]],
        ];
        Expander::$testLimits = $limits;
        try {
            foreach ($chains as $input => $chain) {
                $results = [
                    'readonly' => Carve::renderWithDiagnostics($input, $given, $host),
                    'engine' => Engine::renderWithDiagnostics($input, $given ?? [], $host),
                ];
                foreach ($results as $path => $result) {
                    $entry = $this->first($result->diagnostics, $code);
                    $this->assertSame(['b.crv', $start], [$entry->file, $entry->range?->startOffset], $path);
                    $this->assertSame($chain, $this->sites($entry), $path);
                }
            }
        } finally {
            Expander::$testLimits = null;
        }
    }

    public function testAnExportLossNamesTheIncludeSites(): void
    {
        $files = ['b.crv' => "x\n\n```=latex\nq\n```\n", 'a.crv' => "in\n\n{{ b.crv }}\n"];
        $result = (new MarkdownExporter())->export(Carve::parse("{{ a.crv }}\n", new Options(includes: self::includes($files))));
        $entry = $this->first($result->diagnostics, 'raw-format-dropped');

        $this->assertSame('b.crv', $entry->file);
        $this->assertSame([[null, 0, 11], ['a.crv', 4, 15]], $this->sites($entry));
    }

    public function testAFileIncludedTwiceNamesEachInclude(): void
    {
        $options = new Options(includes: self::includes(['b.crv' => "x `q`{=latex}\n"]));
        $entries = Carve::renderWithDiagnostics("{{ b.crv }}\n\n{{ b.crv }}\n", $options)->diagnostics;

        $this->assertSame([[[null, 0, 11]], [[null, 13, 24]]], array_map($this->sites(...), array_values($entries)));
    }

    public function testALossMovedOutOfItsIncludeKeepsTheIncludeSites(): void
    {
        $files = ['b.crv' => "x `q`{=latex}\n", 'a.crv' => "in\n\n{{ b.crv }}\n"];
        $options = new Options(includes: self::includes($files));
        $hoist = new DocumentTransform('hoist', static function (Document $view): Document {
            $children = [];
            foreach ($view->children as $node) {
                array_push($children, ...($node instanceof IncludeNode ? $node->children : [$node]));
            }

            return $view->withChildren($children);
        });
        $input = "{{ a.crv }}\n\n{{ b.crv }}\n";
        $results = [
            'readonly' => Carve::renderWithDocumentTransforms($input, [$hoist], $options),
            'engine' => Engine::renderWithDocumentTransforms($input, [$hoist], $options),
        ];
        foreach ($results as $path => $result) {
            $this->assertSame(
                [[[null, 0, 11], ['a.crv', 4, 15]], [[null, 13, 24]]],
                array_map($this->sites(...), array_values($result->diagnostics)),
                $path,
            );
        }
    }

    public function testALossKeepsTheIncludeSitesInAChangedView(): void
    {
        $includes = self::includes(['b.crv' => "::: box\ny\n:::\n\n###### h\n", 'a.crv' => "in\n\n{{ b.crv }}\n"]);
        $options = new Options(extensions: [self::refusedBox()], includes: $includes, headingShift: 1);
        $append = new DocumentTransform('append', static fn (Document $view): Document => $view->withChildren(
            [...$view->children, new Paragraph([new Text('end')])],
        ));
        $results = [
            'readonly' => Carve::renderWithDocumentTransforms("{{ a.crv }}\n", [$append], $options),
            'engine' => Engine::renderWithDocumentTransforms("{{ a.crv }}\n", [$append], $options),
        ];
        foreach ($results as $path => $result) {
            foreach (['extension-fallback-rendered', 'heading-shift-above-6'] as $code) {
                $entry = $this->first($result->diagnostics, $code);
                $this->assertSame('b.crv', $entry->file, $path . $code);
                $this->assertSame([[null, 0, 11], ['a.crv', 4, 15]], $this->sites($entry), $path . $code);
            }
        }
    }

    public function testARefusedClaimNamesTheIncludeSites(): void
    {
        $includes = self::includes(['b.crv' => "x\n\n::: box\ny\n:::\n", 'a.crv' => "in\n\n{{ b.crv }}\n"]);
        $options = new Options(extensions: [self::refusedBox()], includes: $includes);
        $results = [
            'readonly' => Carve::renderWithDiagnostics("{{ a.crv }}\n", $options),
            'engine' => Engine::renderWithDiagnostics("{{ a.crv }}\n", $options),
        ];
        foreach ($results as $path => $result) {
            $this->assertCount(1, $result->diagnostics, $path);
            $entry = $result->diagnostics[0];
            $this->assertSame(['extension-fallback-rendered', 'b.crv'], [$entry->code->value, $entry->file], $path);
            $this->assertSame([[null, 0, 11], ['a.crv', 4, 15]], $this->sites($entry), $path);
        }
    }

    public function testALossOfTheTopLevelDocumentHasNoIncludeSites(): void
    {
        $options = new Options(includes: self::includes(['b.crv' => "x\n"]));
        $entry = Carve::renderWithDiagnostics("{{ b.crv }}\n\n`q`{=latex}\n", $options)->diagnostics[0] ?? null;

        $this->assertNotNull($entry);
        $this->assertNull($entry->file);
        $this->assertNull($entry->includedBy);
    }

    public function testTheCommandLineWritesTheIncludeSites(): void
    {
        $dir = sys_get_temp_dir() . '/carve-7871-' . bin2hex(random_bytes(6));
        mkdir($dir);
        file_put_contents($dir . '/main.crv', "a\n\n{{ b.crv }}\n");
        file_put_contents($dir . '/b.crv', "x\n\n{{ c.crv }}\n");
        file_put_contents($dir . '/c.crv', "x\n\n```=latex\nq\n```\n");
        $command = [PHP_BINARY, dirname(__DIR__, 2) . '/bin/carve', 'render', $dir . '/main.crv'];
        exec(implode(' ', array_map(escapeshellarg(...), $command)) . ' 2>&1 >/dev/null', $lines);

        $this->assertSame([
            'c.crv:3:1: warning raw-format-dropped Dropped block raw format "latex" while rendering HTML'
                . ' (included from ' . $dir . '/main.crv:3:1 > b.crv:3:1)',
        ], $lines);
    }

    /**
     * An extension whose transform gives the node of another one.
     */
    private static function refusedBox(): ExtensionDefinition
    {
        return new ExtensionDefinition(
            'test.box',
            '1',
            matcher: new Matcher(BlockExtensionForm::Div, 'box'),
            transform: static fn (): BlockExtension => new BlockExtension([], 'test.other', [new Paragraph([new Text('f')])], '1'),
        );
    }

    /**
     * @param array<string, string> $files
     */
    private static function includes(array $files): Includes
    {
        return new Includes(static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse(
            $files[$request->path],
            $request->path,
        ));
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $entries
     * @param string $code
     */
    private function first(array $entries, string $code): Diagnostic
    {
        foreach ($entries as $entry) {
            if ($entry->channel === Channel::RenderLoss && $entry->code->value === $code) {
                return $entry;
            }
        }
        $this->fail('no ' . $code);
    }

    /**
     * @return list<array{0: string|null, 1: int|null, 2: int|null}>
     */
    private function sites(Diagnostic $entry): array
    {
        return array_map(
            static fn (IncludeSite $site): array => [$site->file, $site->range?->startOffset, $site->range?->endOffset],
            array_values($entry->includedBy ?? []),
        );
    }

    public function testAnAttributeOfADefinitionInAnotherFileIsLocatedAtTheReference(): void
    {
        $file = "p [data-carve-raw][k]\n";
        [$given, $host] = Opts::render(['includes' => ['resolver' => static fn (): array => ['text' => $file, 'id' => 'f.crv']]]);
        $source = "{data-carve-raw=longvalue}\n[k]: /u\n\n{{ f.crv }}\n";
        $results = [
            'readonly' => Carve::renderWithDiagnostics($source, $given, $host),
            'engine' => Engine::renderWithDiagnostics($source, $given ?? [], $host),
        ];
        foreach ($results as $way => $result) {
            $found = [];
            foreach ($result->diagnostics as $loss) {
                if ($loss->code->value === 'carrier-attribute-dropped' && $loss->file === 'f.crv') {
                    $found[] = [$loss->range?->startOffset, $loss->range?->endOffset];
                }
            }
            self::assertSame([[2, 21]], $found, $way);
        }
    }
}
