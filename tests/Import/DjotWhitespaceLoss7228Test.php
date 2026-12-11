<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#7228: Djot whitespace that native source cannot spell is dropped with an `import-whitespace-normalized` hint.
 * Ports the carve-js test `import/test/djot-whitespace-loss-7228.test.ts`.
 */
final class DjotWhitespaceLoss7228Test extends TestCase
{
    /**
     * @return array<string, array{string, string, string}>
     */
    public static function losses(): array
    {
        return [
            'attribute line' => ["word\n{}\nnext\n", "word\nnext\n", 'Djot extra soft break removed'],
            'attribute after a space' => ["Hello. {}\nnext\n", "Hello.\nnext\n", 'Djot plain space before a soft break removed'],
            'leading break' => ["{}{}\nnext\n", "next\n", 'Djot leading soft break removed'],
            'trailing break' => ["word\n{}\n", "word\n", 'Djot trailing soft break removed'],
            'plain space' => ["word \nnext\n", "word\nnext\n", 'Djot plain space before a soft break removed'],
            'carriage return' => ["word \rnext\r", "word\nnext\n", 'Djot plain space before a soft break removed'],
            'strong' => ["*a\n{}\nb*\n", "*a\nb*\n", 'Djot extra soft break removed'],
            'link label' => ["[a\n{}\nb](x){.a}\n", "[a\nb](x){.a}\n", 'Djot extra soft break removed'],
            'link label space' => ["[a \nb](x){.a}\n", "[a\nb](x){.a}\n", 'Djot plain space before a soft break removed'],
            'caption leading' => ["| a |\n|---|\n^ {}\nnext\n", "|= a |\n^ next\n", 'Djot leading soft break removed'],
            'caption trailing' => ["| a |\n|---|\n^ cap\n{}\n", "|= a |\n^ cap\n", 'Djot trailing soft break removed'],
            'note' => ["[^a]: word\n  {}\n  next\n\nref[^a]\n", "[^a]: word\n  next\n\nref[^a]\n", 'Djot extra soft break removed'],
            'attributed colon run' => [":::{.note}\nx \n:::\n", "[:::]{.note}\nx\n\\:::\n", 'Djot plain space before a soft break removed'],
            'spaced colon run' => ["::: {.note}\nx\n:::\n", "\\:::\nx\n\\:::\n", 'Djot plain space before a soft break removed'],
        ];
    }

    #[DataProvider('losses')]
    public function testLoss(string $input, string $source, string $message): void
    {
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'djot']));

        $this->assertSame($source, $result->source);
        $found = array_values(array_filter(
            $result->diagnostics,
            static fn (Diagnostic $d): bool => $d->code->value === 'import-whitespace-normalized',
        ));
        $this->assertCount(1, $found);
        $this->assertSame(
            [$message, 'hint', 'render-loss', 'djot'],
            [$found[0]->message, $found[0]->severity->value, $found[0]->channel->value, $found[0]->foreignType],
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function kept(): array
    {
        return [
            'ordinary break' => ["word\nnext\n"],
            'link label start' => ["[\nnext](x){.a}\n"],
            'link label end' => ["[word\n](x){.a}\n"],
        ];
    }

    #[DataProvider('kept')]
    public function testNoLoss(string $input): void
    {
        $this->assertSame([], Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->diagnostics);
    }

    public function testTicketTree(): void
    {
        $result = Carve::importDocument("word\n{}\nnext\n", ...Opts::import(['from' => 'djot']));

        $this->assertSame("<p>word\nnext</p>", Carve::render($result->source));
    }
}
