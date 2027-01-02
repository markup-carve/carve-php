<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Import\ImportResult;
use MarkupCarve\Carve\Test\Support\ImportTree;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// Ports carve-js import/test/djot-frontmatter-5820.test.ts (carve-js#5820): a leading Djot site envelope is
// frontmatter, not a thematic break and body text.
final class DjotSiteFrontmatter6407Test extends TestCase
{
    public function testKeepsTheEnvelopeAsFrontmatter(): void
    {
        $result = Carve::importDocument("---\nkey: value\n---\n\nBody.", ...Opts::import(['from' => 'djot']));

        self::assertSame("---\nkey: value\n---\n\nBody.\n", $result->source);
        self::assertSame('frontmatter', self::types($result)[0]);
        self::assertSame('<p>Body.</p>', Carve::render($result->source));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function envelopes(): array
    {
        return [
            'typed' => ["--- yaml\nkey: value\n---\n\nBody"],
            'typed-upper' => ["--- YAML\nkey: value\n---\n\nBody"],
            'closer-spaces' => ["---\nkey: value\n---  \nBody"],
            'comments-only' => ["---\n# comment\n---\nBody"],
            'flow-mapping' => ["---\n{title: Example}\n---\nBody"],
            'nested-flow-mapping' => ["---\n{title: {en: Example}}\n---\nBody"],
            'empty-flow-mapping' => ["---\n{}\n---\nBody"],
            'sequence' => ["---\n- item\n---\nBody"],
            'flow-sequence' => ["---\n[one, two]\n---\nBody"],
            'indented-key' => ["---\n  title: Example\n---\nBody"],
            'crlf' => ["---\r\nkey: value\r\n---\r\nBody"],
            'bom' => ["\u{FEFF}---\nkey: value\n---\nBody"],
        ];
    }

    #[DataProvider('envelopes')]
    public function testReadsEachEnvelopeShape(string $input): void
    {
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'djot']));

        self::assertSame('frontmatter', self::types($result)[0]);
        self::assertSame('<p>Body</p>', Carve::render($result->source));
    }

    public function testKeepsBreaksAroundAnEmptyOrPlainBody(): void
    {
        $empty = Carve::importDocument("---\n\n---\nBody", ...Opts::import(['from' => 'djot']));
        $plain = Carve::importDocument("---\nnot yaml\n---\nBody", ...Opts::import(['from' => 'djot']));

        self::assertSame(['thematic_break', 'thematic_break', 'paragraph'], self::types($empty));
        self::assertNotSame('frontmatter', self::types($plain)[0]);
    }

    public function testReportsADroppedAttributeOnItsSourceLine(): void
    {
        $result = Carve::importDocument("---\ntitle: page\n---\n{.c}\n[^n]: note\n\nx[^n]", ...Opts::import(['from' => 'djot']));

        self::assertStringStartsWith("---\ntitle: page\n---\n\n[^n]: note\n", $result->source);
        self::assertSame(
            [['import-attribute-dropped', 4]],
            array_map(static fn ($d): array => [$d->code->value, $d->sourceLine], $result->diagnostics),
        );
    }

    /**
     * @return array<string>
     */
    private static function types(ImportResult $result): array
    {
        $children = ImportTree::array($result)['children'] ?? null;
        self::assertIsArray($children);

        return array_map(
            static fn (mixed $node): string => is_array($node) && is_string($node['type'] ?? null) ? $node['type'] : '',
            $children,
        );
    }

    public function testALongEnvelopeStaysFrontmatter(): void
    {
        $envelope = "--- yaml\n" . str_repeat("key: value\n", 30000) . "---\n";
        $result = Carve::importDocument($envelope . "\nBody.\n", ...Opts::import(['from' => 'djot']));

        self::assertSame(['frontmatter', 'paragraph'], self::types($result));
    }
}
