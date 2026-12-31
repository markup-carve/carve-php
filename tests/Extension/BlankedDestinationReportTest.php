<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Extension\ClosureRenderer;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Output\Element;
use MarkupCarve\Carve\Extension\Output\Fragment;
use MarkupCarve\Carve\Extension\Output\OutputNode;
use MarkupCarve\Carve\Extension\RenderHost;
use MarkupCarve\Carve\Extension\Tabs;
use MarkupCarve\Carve\Option\UrlPolicy;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-H-159, C2-H-160, C2-X-085: a denied destination that `RenderHost::attributes()` gives blanked is reported where the
 * output writes it.
 */
final class BlankedDestinationReportTest extends TestCase
{
    /**
     * @var string
     */
    private const TABS = ":::: tabs\n::: tab \"One\"\nF\n:::\n::::\n";

    /**
     * @return array<string, array{0: string, 1: string, 2: list<array{string, int, int}>, 3?: \MarkupCarve\Carve\Option\UrlPolicy}>
     */
    public static function sources(): array
    {
        $https = new UrlPolicy(allow: ['https']);

        return [
            'href' => ['{href=javascript:x}', 'href=""', [['/children/0', 0, 54]]],
            'below a paragraph' => ["a\n\n{href=javascript:x}", 'href=""', [['/children/1', 3, 57]]],
            'a name in capitals' => ['{HREF=javascript:x}', 'HREF=""', [['/children/0', 0, 54]]],
            'two attributes' => ['{href=javascript:x src=data:y}', 'href="" src=""', [['/children/0', 0, 65], ['/children/0', 0, 65]]],
            'no URL sink' => ['{title="javascript:x"}', 'title=""', []],
            'an empty value' => ['{href=""}', 'href=""', []],
            'both filters fail' => ['{href=javascript:x}', 'href=""', [['/children/0', 0, 54]], $https],
            'only the URL policy fails' => ['{href=ftp:x}', 'href=""', [['/children/0', 0, 47]], $https],
        ];
    }

    /**
     * @param string $before
     * @param string $written
     * @param list<array{string, int, int}> $reports
     * @param \MarkupCarve\Carve\Option\UrlPolicy|null $policy
     */
    #[DataProvider('sources')]
    public function testEachDeniedDestinationIsReportedOnce(
        string $before,
        string $written,
        array $reports,
        ?UrlPolicy $policy = null,
    ): void {
        $options = new Options(extensions: [Tabs::bundle()], urlPolicy: $policy ?? new UrlPolicy());
        $result = Carve::renderWithDiagnostics($before . "\n" . self::TABS, $options);

        self::assertStringContainsString('<div class="tabs" ' . $written . ' role="group"', $result->html);
        self::assertSame(
            array_map(static fn (array $report): array => ['destination-denied', 'error', ...$report], $reports),
            array_map(static fn (Diagnostic $diagnostic): array => [
                $diagnostic->code->value,
                $diagnostic->severity->value,
                $diagnostic->path,
                $diagnostic->range?->startOffset,
                $diagnostic->range?->endOffset,
            ], $result->diagnostics),
        );
    }

    /**
     * @return array<string, array{int, string}>
     */
    public static function uses(): array
    {
        return ['discarded' => [0, ''], 'written' => [1, '<i href=""></i>'], 'written twice' => [2, '<i href=""></i><i href=""></i>']];
    }

    #[DataProvider('uses')]
    public function testTheReportFollowsTheWrite(int $times, string $html): void
    {
        $renderer = new ClosureRenderer(static function (BlockExtension $node, RenderHost $host) use ($times): OutputNode {
            $attributes = $host->attributes($node);

            return new Fragment(array_map(static fn (): Element => new Element('i', $attributes), array_fill(0, $times, null)));
        });
        $extension = new ExtensionDefinition('ex.k', '1', renderer: $renderer);
        $tree = Carve::decodeTree(json_encode([
            'type' => 'document',
            'astVersion' => '3.0',
            'extensions' => [['name' => 'ex.k', 'version' => '1', 'required' => false, 'slots' => []]],
            'children' => [
                [
                    'type' => 'block_extension',
                    'name' => 'ex.k',
                    'version' => '1',
                    'children' => [],
                    'fallback' => [],
                    'attrs' => ['keyValues' => [['href', 'javascript:x']]],
                ],
            ],
        ], JSON_THROW_ON_ERROR));
        $result = Carve::renderWithDiagnostics($tree, new Options(extensions: [$extension]));

        self::assertSame($html, $result->html);
        self::assertSame(
            array_fill(0, $times, 'destination-denied'),
            array_map(static fn (Diagnostic $diagnostic): string => $diagnostic->code->value, $result->diagnostics),
        );
    }

    public function testTheReportNamesTheOuterNodeAfterANestedOne(): void
    {
        $renderer = new ClosureRenderer(static fn (BlockExtension $node, RenderHost $host): OutputNode => new Fragment([
            $host->content($node->children),
            new Element('i', $host->attributes($node)),
        ]));
        $extension = new ExtensionDefinition('ex.k', '1', renderer: $renderer);
        $node = ['type' => 'block_extension', 'name' => 'ex.k', 'version' => '1', 'fallback' => []];
        $tree = Carve::decodeTree(json_encode([
            'type' => 'document',
            'astVersion' => '3.0',
            'extensions' => [['name' => 'ex.k', 'version' => '1', 'required' => false, 'slots' => []]],
            'children' => [
                $node + ['children' => [$node + ['children' => []]], 'attrs' => ['keyValues' => [['href', 'javascript:x']]]],
            ],
        ], JSON_THROW_ON_ERROR));
        $result = Carve::renderWithDiagnostics($tree, new Options(extensions: [$extension]));

        $paths = array_map(static fn (Diagnostic $diagnostic): ?string => $diagnostic->path, $result->diagnostics);
        self::assertSame(['/children/0'], $paths);
    }

    public function testTheEnginePathReportsToo(): void
    {
        $options = Opts::of(['extensions' => ['carve.details'], 'renderers' => ['carve.details' => 'standard']]);
        $source = "{href=javascript:x}\n::: details \"Sum\"\nBody.\n:::\n";
        $result = Carve::renderWithDocumentTransforms($source, [], $options);

        self::assertStringStartsWith('<details href="">', $result->html);
        self::assertSame(['destination-denied'], array_map(
            static fn (Diagnostic $diagnostic): string => $diagnostic->code->value,
            $result->diagnostics,
        ));
    }
}
