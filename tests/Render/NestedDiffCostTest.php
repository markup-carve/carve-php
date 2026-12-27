<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Option\Social;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-H-221: a diff renders the content of a changed inline node once, however many nodes stand around it. The mention
 * beside the change counts the renders.
 */
final class NestedDiffCostTest extends TestCase
{
    /**
     * @return array<string, array{array<\MarkupCarve\Carve\Extension\ExtensionDefinition>}>
     */
    public static function paths(): array
    {
        $same = static fn (Document $view): Document => $view;

        return [
            'readonly' => [[]],
            'engine' => [[new ExtensionDefinition('org.example.a', '1.0', documentTransform: $same)]],
        ];
    }

    /**
     * @param array<\MarkupCarve\Carve\Extension\ExtensionDefinition> $extensions
     */
    #[DataProvider('paths')]
    public function testNestedSnippetsRenderTheirContentOnce(array $extensions): void
    {
        [$html, $calls] = self::diff(2, 3, $extensions);

        self::assertSame(
            '<p>See ' . str_repeat('<strong><em lang="de"><span class="x">', 2)
            . '<span class="mention"><strong>@bob</strong></span> <del class="carve-diff">X</del><ins class="carve-diff">Y</ins>'
            . str_repeat('</span></em></strong>', 2) . '</p>',
            $html,
        );
        self::assertSame($calls, self::diff(8, 30, $extensions)[1]);
    }

    /**
     * @param int $snippets
     * @param int $levels The nodes in each snippet, around the use of the next one.
     * @param array<\MarkupCarve\Carve\Extension\ExtensionDefinition> $extensions
     *
     * @return array{string, int}
     */
    private static function diff(int $snippets, int $levels, array $extensions): array
    {
        $calls = 0;
        $count = static function () use (&$calls): ?string {
            $calls++;

            return null;
        };
        $html = Carve::renderDiff(
            Carve::parse(self::source($snippets, $levels, 'X')),
            Carve::parse(self::source($snippets, $levels, 'Y')),
            new Options(extensions: $extensions, social: new Social(resolveMention: $count)),
        );

        return [$html, $calls];
    }

    private static function source(int $snippets, int $levels, string $text): string
    {
        $out = '';
        for ($i = 0; $i < $snippets; $i++) {
            $body = $i === $snippets - 1 ? '@bob ' . $text : '{{ $s' . ($i + 1) . ' }}';
            for ($level = 0; $level < $levels; $level++) {
                $body = match ($level % 3) {
                    0 => '[' . $body . ']{.x}',
                    1 => '{/' . $body . '/}{lang=de}',
                    default => '{*' . $body . '*}',
                };
            }
            $out .= '{$s' . $i . '}: ' . $body . "\n\n";
        }

        return $out . 'See {{ $s0 }}' . "\n";
    }
}
