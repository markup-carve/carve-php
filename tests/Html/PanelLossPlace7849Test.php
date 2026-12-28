<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use Closure;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Extension\Output\Attribute;
use MarkupCarve\Carve\Extension\Output\Element;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * C2-A-173, C2-H-205: a loss of a captioned claimed fence names its extension node, in a figure group as elsewhere.
 */
final class PanelLossPlace7849Test extends TestCase
{
    /**
     * @var string
     */
    private const NAME = 'carve.imgFence.img';

    /**
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function hosts(): array
    {
        return [
            'panel' => [":::figure\n```img\n```\n^ #\n:::\n", ['/children/0/children/0 10-24']],
            'panels with attributes and without a caption' => [
                "::: figure\n{#p .c}\n```img\nx\n```\n^ one\n\n```img\nz\n```\n:::\n^ all\n",
                ['/children/0/children/0 11-37', '/children/0/children/1 39-51'],
            ],
            'top level' => ["{.c}\n```img\na\n```\n^ cap\n", ['/children/0 0-23']],
            'div' => ["::: note\n```img\na\n```\n^ cap\n:::\n", ['/children/0/children/0 9-27']],
            'group in a list item' => [
                "- a\n\n  ::: figure\n  ```img\n  a\n  ```\n  ^ cap\n  :::\n",
                ['/children/0/children/0/children/1/children/0 20-44'],
            ],
            'group in a grid' => [
                ":::: grid\n::: figure\n```img\na\n```\n^ cap\n:::\n::::\n",
                ['/children/0/children/0/children/0 21-39'],
            ],
            'list table' => [
                "::: list-table\n- - a\n  - ```img\n    a\n    ```\n    ^ cap\n:::\n",
                ['/children/0/children/0/children/0/children/0/children/1/children/0 25-55'],
            ],
        ];
    }

    /**
     * @param string $source
     * @param list<string> $places
     */
    #[DataProvider('hosts')]
    public function testFallbackWithoutARendererNamesThePanel(string $source, array $places): void
    {
        $this->assertPlaces('extension-fallback-rendered', $source, $places, null);
    }

    /**
     * @param string $source
     * @param list<string> $places
     */
    #[DataProvider('hosts')]
    public function testFailedRendererNamesThePanel(string $source, array $places): void
    {
        $this->assertPlaces('extension-renderer-failed', $source, $places, static fn () => throw new RuntimeException('x'));
    }

    /**
     * @param string $source
     * @param list<string> $places
     */
    #[DataProvider('hosts')]
    public function testDeniedDestinationOfTheOutputNamesThePanel(string $source, array $places): void
    {
        $render = static fn (): Element => new Element('a', [new Attribute('href', 'javascript:x')]);
        $this->assertPlaces('destination-denied', $source, $places, $render);
    }

    /**
     * C2-H-205: the render reaches the extension node before it writes its attributes.
     */
    public function testTheExtensionStandsBeforeItsDroppedAttribute(): void
    {
        $sources = [
            '/children/0/children/0' => "::: figure\n{data-marker=x}\n```img\n```\n^ c\n:::\n",
            '/children/0' => "{data-marker=x}\n```img\n```\n",
        ];
        foreach ($sources as $path => $source) {
            $options = Opts::render(['extensions' => [self::NAME]])[0];
            $results = [Carve::renderWithDiagnostics($source, $options), Engine::renderWithDiagnostics($source, $options ?? [])];
            foreach ($results as $result) {
                $this->assertSame(
                    ['extension-fallback-rendered ' . $path, 'carrier-attribute-dropped ' . $path],
                    array_map(static fn ($entry): string => $entry->code->value . ' ' . $entry->path, $result->diagnostics),
                );
            }
        }
    }

    /**
     * @param string $code
     * @param string $source
     * @param list<string> $places
     * @param \Closure|null $renderer
     */
    private function assertPlaces(string $code, string $source, array $places, ?Closure $renderer): void
    {
        [$options, $host] = Opts::render(
            ['extensions' => [self::NAME]] + ($renderer === null ? [] : ['renderers' => [self::NAME => $renderer]]),
        );
        $expected = array_map(static fn (string $place): string => $code . ' ' . $place, $places);
        $results = [
            'readonly' => Carve::renderWithDiagnostics($source, $options, $host),
            'engine' => Engine::renderWithDiagnostics($source, $options ?? [], $host),
        ];
        foreach ($results as $path => $result) {
            $found = [];
            foreach ($result->diagnostics as $entry) {
                if ($entry->channel === Channel::RenderLoss) {
                    $found[] = $entry->code->value . ' ' . $entry->path
                        . ' ' . $entry->range?->startOffset . '-' . $entry->range?->endOffset;
                }
            }
            $this->assertSame($expected, $found, $path);
        }
    }
}
