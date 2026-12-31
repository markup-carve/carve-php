<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveRenderError;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-M-082: `strictLosses` changes the severity of a loss and no other field of its entry.
 */
final class StrictLossFieldsTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function losses(): array
    {
        return [
            'GFM excess cell' => ['gfm', "| a |\n|---|\n| 1 | 2 |\n"],
            'Markdown fence info' => ['markdown', "```js foo=1\nx\n```\n"],
            'Djot note attributes' => ['djot', "{.a}\n[^1]: x\n\nb[^1]\n"],
            'Djot attributes without a block' => ['djot', "x\n\n{#q .a}\n"],
        ];
    }

    #[DataProvider('losses')]
    public function testOnlyTheSeverityChanges(string $from, string $source): void
    {
        $expected = [];
        $located = 0;
        foreach (Carve::importDocument($source, ...Opts::import(['from' => $from]))->diagnostics as $loss) {
            if ($loss->channel !== Channel::RenderLoss) {
                continue;
            }
            $located += $loss->sourceLine !== null && $loss->fidelity !== null && $loss->confidence !== null ? 1 : 0;
            $expected[] = ['severity' => 'error'] + $loss->jsonSerialize();
        }
        self::assertSame(1, $located);

        self::assertEquals($expected, array_map(
            static fn (Diagnostic $loss): array => $loss->jsonSerialize(),
            $this->strictLosses($from, $source),
        ));
    }

    /**
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function strictLosses(string $from, string $source): array
    {
        try {
            $entries = Carve::importDocument($source, ...Opts::import(['from' => $from, 'strictLosses' => true]))->diagnostics;
        } catch (CarveRenderError $error) {
            $entries = $error->diagnostics;
        }

        return array_values(array_filter($entries, static fn (Diagnostic $d): bool => $d->channel === Channel::RenderLoss));
    }
}
