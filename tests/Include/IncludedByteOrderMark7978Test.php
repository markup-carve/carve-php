<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Include;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-B-165: only one byte-order mark at the start of a source is skipped, in an included file too.
 */
final class IncludedByteOrderMark7978Test extends TestCase
{
    /**
     * @var string
     */
    private const MARK = "\u{FEFF}";

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function files(): array
    {
        return [
            'one mark' => ['{{ part.crv }}', self::MARK . "= Title\n", '<h1 id="Title">Title</h1>'],
            'two marks' => ['{{ part.crv }}', self::MARK . self::MARK . "= Title\n", '<p>' . self::MARK . '= Title</p>'],
            'a mark on a later selected line' => [
                '{{ part.crv @lines:2-2 }}', "x\n" . self::MARK . "= Title\n", '<p>' . self::MARK . '= Title</p>',
            ],
            'two marks before frontmatter' => [
                '{{ part.crv }}',
                self::MARK . self::MARK . "---\na: b\n---\n",
                '<p>' . self::MARK . "—\na: b\n—</p>",
            ],
        ];
    }

    #[DataProvider('files')]
    public function testOnlyTheMarkAtTheStartOfTheFileIsSkipped(string $main, string $part, string $html): void
    {
        self::assertSame($html, Carve::render($main . "\n", $this->options($part)));
        $resolver = static fn (array $request): array => ['text' => $part, 'id' => $request['path']];
        self::assertSame($html, Engine::render($main . "\n", ['sections' => false, 'includes' => ['resolver' => $resolver]]));
    }

    public function testTheIncludedFileReadsAsItReadsOnItsOwn(): void
    {
        $part = self::MARK . self::MARK . "= Title\n";

        self::assertSame(Carve::render($part), Carve::render("{{ part.crv }}\n", $this->options($part)));
    }

    private function options(string $part): Options
    {
        return new Options(sections: false, includes: new Includes(
            resolver: static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse($part, $request->path),
        ));
    }
}
