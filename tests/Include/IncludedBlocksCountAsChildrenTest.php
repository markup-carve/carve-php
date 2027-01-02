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
    private const FILES = [

        'text.crv' => "x\n",
        'note.crv' => "do it[^q]\n\n[^q]: n\n",
        'only.crv' => "[^q]: n\n",
        'raw.crv' => "{data-carve-raw=x}\n[^q]: n\n",
        'rawtext.crv' => "x\n\n{data-carve-raw=x}\n[^q]: n\n",
        'inner.crv' => "inner\n",
    ];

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
            'text beside its own' => ["- [x] me\n\n  {{ inner.crv }}\n", 'me inner'],
            'a snippet that uses itself' => [
                "- [x] {{ \$a }}\n\n{\$a}: One {{ \$b }}\n\n{\$b}: Two {{ \$a }}\n", 'One Two {{ $a }}',
            ],
            'a note only' => ["- [x] {{ only.crv }}\n", 'Task'],
        ];
    }

    #[DataProvider('tasks')]
    public function testAnIncludedNoteGivesATaskItemNoName(string $source, string $name): void
    {
        foreach ([RenderProfile::Full, RenderProfile::Comment, RenderProfile::Minimal] as $profile) {
            self::assertStringContainsString('aria-label="' . $name . '"', Carve::render($source, self::options($profile)));
        }
        $options = self::options();
        $diff = Carve::renderDiff(Carve::parse($source, $options), Carve::parse($source . "\nb\n", $options), $options);
        self::assertStringContainsString('aria-label="' . $name . '"', $diff);
    }

    /**
     * @return array<string, array{string, list<array{string, string|null, string}>}>
     */
    public static function reports(): array
    {
        $note = "{data-carve-raw=x}\n[^q]: n\n";
        $body = '/children/0/children/1/children/0/children/';
        $dropped = static fn (int $at): array => ['carrier-attribute-dropped', 'f', $body . $at];
        $denied = static fn (int $at): array => ['destination-denied', 'f', $body . $at . '/children/0/href'];

        return [
            'a note only' => [$note, [$dropped(0)]],
            'a note behind the paragraph' => ["[a](javascript:a)\n\n" . $note, [$denied(0), $dropped(1)]],
            'a note in front of the paragraph' => [$note . "\n[a](javascript:a)\n", [$dropped(0), $denied(1)]],
        ];
    }

    /**
     * C2-H-116, C2-H-205: the description is written bare, and what its note reports keeps its place and order.
     *
     * @param string $file
     * @param list<array{string, string|null, string}> $expected
     */
    #[DataProvider('reports')]
    public function testAnIncludedNoteInADescriptionReportsItsReservedName(string $file, array $expected): void
    {
        $resolver = static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse($file, $request->path);
        foreach ([null, 1] as $max) {
            $includes = new Includes(resolver: $resolver);
            $options = $max === null ? new Options(includes: $includes) : new Options(includes: $includes, maxLosses: $max);
            $found = [];
            foreach (Carve::renderWithDiagnostics(":: T\n: {{ f }}\n", $options)->diagnostics as $entry) {
                $found[] = [(string)$entry->code->value, $entry->file, $entry->path];
            }
            self::assertSame(array_slice($expected, 0, $max), $found);
        }
    }

    private static function options(RenderProfile $profile = RenderProfile::Full): Options
    {
        $includes = new Includes(resolver: static fn (IncludeRequest $request): IncludeResponse => isset(self::FILES[$request->path])
            ? new IncludeResponse(self::FILES[$request->path], $request->path)
            : new IncludeResponse(failure: IncludeFailure::NotFound));

        return $profile === RenderProfile::Full ? new Options(includes: $includes) : new Options(includes: $includes, profile: $profile);
    }
}
