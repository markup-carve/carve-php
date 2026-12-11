<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Extension\ClosureRenderer;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\NodeRenderer;
use MarkupCarve\Carve\Extension\Output\InvalidOutput;
use MarkupCarve\Carve\Extension\Output\OutputNode;
use MarkupCarve\Carve\Extension\RenderHost;
use MarkupCarve\Carve\Html\HtmlRenderer;
use MarkupCarve\Carve\Json\TreeReader;
use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Test\Support\OutputJson;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * CC-3341 to CC-3357 (carve#7848, copied from markup-carve/carve 3812118b) and CC-3571, CC-3572 (carve#7855, from
 * 5737f885): structured renderer output, its check
 * (C2-X-084) and its serializer (C2-X-085), on the typed and the engine render paths.
 */
final class StructuredOutputCasesTest extends TestCase
{
    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function cases(): array
    {
        $rows = json_decode((string)file_get_contents(__DIR__ . '/fixtures/structured-output-cases.json'), true, 4096, JSON_THROW_ON_ERROR);
        self::assertIsArray($rows);
        $cases = [];
        foreach ($rows as $row) {
            self::assertIsArray($row);
            $cases[(string)$row['id']] = [$row];
        }

        return $cases;
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('cases')]
    public function testTypedPath(array $case): void
    {
        $tree = Carve::decodeTree(json_encode($case['tree'], JSON_THROW_ON_ERROR));
        $result = Carve::renderWithDiagnostics($tree, ...Opts::render(self::options($case)));
        $this->assertSame($case['expected']['html'], $result->html);
        $this->assertSame(self::expectedCodes($case), self::codes($result->diagnostics));
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('cases')]
    public function testEnginePath(array $case): void
    {
        $options = self::options($case);
        $node = TreeReader::read(json_encode($case['tree'], JSON_THROW_ON_ERROR), $options);
        $this->assertSame($case['expected']['html'], HtmlRenderer::render($node, Options::from($options)));
    }

    /**
     * The corpus spelling `renderers: {name: {output, trustedRaw?}}` as a registration whose renderer returns that output.
     *
     * @param array<string, mixed> $case
     *
     * @return array<string, mixed>
     */
    private static function options(array $case): array
    {
        $options = $case['options'];
        $extensions = [];
        foreach ($options['renderers'] as $name => $entry) {
            $json = $entry['output'];
            // A binding reads the JSON output in the renderer call, so a value that is no output node fails it.
            $extensions[] = new ExtensionDefinition(
                (string)$name,
                '1',
                renderer: static fn (Node $node, RenderHost $host): OutputNode => OutputJson::read($json),
                trustedRaw: $entry['trustedRaw'] ?? false,
            );
        }
        unset($options['renderers']);
        $options['extensions'] = $extensions;

        return $options;
    }

    /**
     * @param array<string, mixed> $case
     *
     * @return array<string>
     */
    private static function expectedCodes(array $case): array
    {
        return array_map(static fn (array $d): string => $d['code'] . ' ' . $d['severity'], $case['expected']['diagnostics']);
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return array<string>
     */
    private static function codes(array $diagnostics): array
    {
        $out = [];
        foreach ($diagnostics as $d) {
            if ($d->channel->value === 'render-loss') {
                $out[] = $d->code->value . ' ' . $d->severity->value;
            }
        }

        return $out;
    }

    public function testOutputThatIsNoNodeFailsToRead(): void
    {
        $text = static fn (Node $n, RenderHost $h): OutputNode => OutputJson::read(['type' => 'text', 'value' => 'x']);
        $this->assertInstanceOf(NodeRenderer::class, new ClosureRenderer($text));
        $this->expectException(InvalidOutput::class);
        OutputJson::read(['type' => 'element', 'name' => 'span', 'attributes' => [['data-n', 3]]]);
    }
}
