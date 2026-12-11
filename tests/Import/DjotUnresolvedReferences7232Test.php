<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DjotUnresolvedReferences7232Test extends TestCase
{
    /**
     * @var string
     */
    private const LINK_LOSS = 'An unresolved Djot reference loses its link element.';

    /**
     * @var string
     */
    private const IMAGE_LOSS = 'An unresolved Djot image reference loses its image element.';

    /**
     * @return iterable<string, array{string, string, array<string>}>
     */
    public static function losses(): iterable
    {
        yield 'link' => ['x [a][] y', "x [a][] y\n", [self::LINK_LOSS]];
        yield 'full link' => ['[x][y]{.c}', "[x][y]{.c}\n", [self::LINK_LOSS]];
        yield 'image' => ['x ![a][] y', "x ![a][] y\n", [self::IMAGE_LOSS]];
        yield 'quote' => ['> [a][]', "> [a][]\n", [self::LINK_LOSS]];
        yield 'note' => ["[^n]\n\n[^n]: [q][]", "[^n]\n\n[^n]: [q][]\n", [self::LINK_LOSS]];
        yield 'two links' => ['[a][] [b][]', "[a][] [b][]\n", [self::LINK_LOSS, self::LINK_LOSS]];
        yield 'resolved' => ["[a][]\n\n[a]: /u", "[a](/u)\n", []];
        yield 'blank explicit label' => ['[x][ ]', "[x][ ]\n", [self::LINK_LOSS]];
        yield 'empty link text and label' => ['[][]', "[][]\n", [self::LINK_LOSS]];
        yield 'empty image alt and label' => ['![][]', "![][]\n", [self::IMAGE_LOSS]];
        yield 'formatted blank link' => ['[*x*][ ]', "[*x*][ ]\n", [self::LINK_LOSS]];
        yield 'formatted blank image' => ['![_x_][ ]', "![x][ ]\n", [self::IMAGE_LOSS]];
        yield 'blank link attributes' => ['[x][ ]{.c}', "[x]{.c}\n", [self::LINK_LOSS]];

        // The Djot library reads NUL as U+FFFD; djot.js keeps the two apart, so neither reference resolves.
        yield 'NUL heading, link' => ["# a\0\n\n[a\u{FFFD}][]", "= a\u{FFFD}\n\n\\[a\u{FFFD}]\\[]\n", [self::LINK_LOSS]];
        yield 'NUL heading, image' => ["# a\0\n\n![a\u{FFFD}][]", "= a\u{FFFD}\n\n![a\u{FFFD}][]\n", [self::IMAGE_LOSS]];

        yield 'NUL heading, formatted label and attributes' => [
            "# a\0\n\n[*x*][a\u{FFFD}]{.c}",
            "= a\u{FFFD}\n\n\\[*x*]\\[a\u{FFFD}]{.c}\n",
            [self::LINK_LOSS],
        ];

        yield 'NUL heading, NUL label' => ["# a\0\n\n[a\0][]", "= a\u{FFFD}\n\n[a\u{FFFD}](#a\u{FFFD})\n", []];
        yield 'NUL definition' => ["[a\u{FFFD}][]\n\n[a\0]: /u", "[a\u{FFFD}][]\n", [self::LINK_LOSS]];
        yield 'heading key from emphasis' => ["# x\n\n[y][*x*]", "= x\n\n\\[y][\\*x*]\n", [self::LINK_LOSS]];
    }

    /**
     * @param string $input
     * @param string $expected
     * @param array<string> $messages
     */
    #[DataProvider('losses')]
    public function testReportsTheLostElement(string $input, string $expected, array $messages): void
    {
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'djot']));

        self::assertSame($expected, $result->source);
        self::assertSame($messages, array_map(static fn ($d): string => $d->message, $result->diagnostics));
        foreach ($result->diagnostics as $diagnostic) {
            self::assertSame(['structure-unspellable', 'render-loss'], [$diagnostic->code->value, $diagnostic->channel->value]);
        }
    }

    public function testInputHoldingEveryCandidateSentinelKeepsTheLibraryReading(): void
    {
        $private = '';
        for ($code = 0xF000; $code <= 0xF8FF; $code++) {
            $private .= mb_chr($code, 'UTF-8');
        }
        $result = Carve::importDocument("# a\0\n\n[a\u{FFFD}][] " . $private, ...Opts::import(['from' => 'djot']));

        self::assertStringStartsWith("= a\u{FFFD}\n\n[a\u{FFFD}](#a\u{FFFD}) ", $result->source);
    }

    public function testImageSourceRendersAsText(): void
    {
        $result = Carve::importDocument("# a\0\n\n![a\u{FFFD}][]", ...Opts::import(['from' => 'djot']));

        self::assertSame(
            "<section id=\"a\u{FFFD}\">\n  <h1>a\u{FFFD}</h1>\n  <p>![a\u{FFFD}][]</p>\n</section>",
            Carve::render($result->source),
        );
    }

    public function testBlankImageReferenceWithAttributesReportsOnlyTheUnknownSource(): void
    {
        $result = Carve::importDocument('![][]{.c}', ...Opts::import(['from' => 'djot']));

        self::assertSame("![](){.c}\n", $result->source);
        self::assertSame(['image-src-unknown'], $result->codes());
    }
}
