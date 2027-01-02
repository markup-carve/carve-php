<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Include;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Include\IncludeFailure;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-N-075: the blocks of an expanded include stand in its place, for a description and for the name of a task item.
 */
final class IncludedBlocksCountAsChildrenTest extends TestCase
{
    /**
     * @var array<string, string>
     */
    private const FILES = ['text.crv' => "x\n", 'note.crv' => "do it[^q]\n\n[^q]: n\n", 'only.crv' => "[^q]: n\n"];

    public function testADescriptionWritesAnIncludedParagraphBare(): void
    {
        self::assertStringContainsString('<dd>x</dd>', Carve::render(":: T\n: {{ text.crv }}\n", self::options()));
        self::assertStringContainsString("<p>x</p>\n    <p>y</p>", Carve::render(":: T\n: {{ text.crv }}\n\n  y\n", self::options()));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function tasks(): array
    {
        return [
            'text with a note' => ["- [x] {{ note.crv }}\n", 'do it'],
            'text with a note in a quote' => ["- [x] > {{ note.crv }}\n", 'do it'],
            'a note only' => ["- [x] {{ only.crv }}\n", 'Task'],
        ];
    }

    #[DataProvider('tasks')]
    public function testAnIncludedNoteGivesATaskItemNoName(string $source, string $name): void
    {
        foreach ([RenderProfile::Full, RenderProfile::Comment] as $profile) {
            self::assertStringContainsString('aria-label="' . $name . '"', Carve::render($source, self::options($profile)));
        }
        $options = self::options();
        $diff = Carve::renderDiff(Carve::parse($source, $options), Carve::parse($source . "\nb\n", $options), $options);
        self::assertStringContainsString('aria-label="' . $name . '"', $diff);
    }

    private static function options(RenderProfile $profile = RenderProfile::Full): Options
    {
        $includes = new Includes(resolver: static fn (IncludeRequest $request): IncludeResponse => isset(self::FILES[$request->path])
            ? new IncludeResponse(self::FILES[$request->path], $request->path)
            : new IncludeResponse(failure: IncludeFailure::NotFound));

        return $profile === RenderProfile::Full ? new Options(includes: $includes) : new Options(includes: $includes, profile: $profile);
    }
}
