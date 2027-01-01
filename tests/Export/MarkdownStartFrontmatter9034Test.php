<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Export\MarkdownExporter;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The start of a Markdown export does not read as frontmatter (C2-T-084, carve#9034).
 */
final class MarkdownStartFrontmatter9034Test extends TestCase
{
    /**
     * @var string
     */
    private const A = '<abbr title="x">A</abbr>';

    /**
     * @return array<string, array{0: string, 1: string, 2: list<string>}>
     *   The source, its Markdown, and the block types a GFM import reads from it.
     */
    public static function guarded(): array
    {
        $breaks = ['thematic_break', 'paragraph', 'thematic_break'];

        return [
            'CC-9713' => ["*[A]: x\n\n***\n\nk: A\n\n***\n", "***\n\nk: " . self::A . "\n\n---\n", $breaks],
            'CC-9714' => ["*[A]: x\n\n+++\nk = A\n+++\n", "\\+++\nk = " . self::A . "\n+++\n", ['paragraph']],
            'a break at the start of the document' => ["***\n\nk: b\n\n***\n", "***\n\nk: b\n\n---\n", $breaks],
            'pluses at the start of the document' => ["+++\nk = b\n+++\n", "\\+++\nk = b\n+++\n", ['paragraph']],
            'pluses that close in a later paragraph' => [
                "+++\n\nk\n\n+++\n\nb\n",
                "\\+++\n\nk\n\n+++\n\nb\n",
                ['paragraph', 'paragraph', 'paragraph', 'paragraph'],
            ],
            'a break behind a left-out metadata block' => [
                "*[A]: x\n\n---yaml\nq: 1\n---\n\n***\n\nk: A\n\n***\n",
                "***\n\nk: " . self::A . "\n\n---\n",
                $breaks,
            ],
            'text behind the closing fence' => [
                "***\n\nk: b\n\n***\n\nc\n",
                "***\n\nk: b\n\n---\n\nc\n",
                [...$breaks, 'paragraph'],
            ],
            'a heading that YAML takes as a comment' => [
                "***\n\n= h\n\nk: b\n\n***\n",
                "***\n\n# h\n\nk: b\n\n---\n",
                ['thematic_break', 'heading', 'paragraph', 'thematic_break'],
            ],
            'a break in a flattened container' => ["::: x\n***\n\nk: b\n:::\n\n***\n", "***\n\nk: b\n\n---\n", $breaks],
            'a typed opener written as text' => [
                "\\-\\-\\- yaml\nk: b\n\n***\n",
                "\\--- yaml\nk: b\n\n---\n",
                ['paragraph', 'thematic_break'],
            ],
            'a byte-order mark before the text' => [
                "*[A]: x\n\n\u{FEFF}+++\nk\n+++\n",
                "\u{FEFF}\\+++\nk\n+++\n",
                ['paragraph'],
            ],
        ];
    }

    /**
     * @param string $source
     * @param string $output
     * @param list<string> $types
     */
    #[DataProvider('guarded')]
    public function testTheStartKeepsItsBlocks(string $source, string $output, array $types): void
    {
        self::assertSame($output, $this->written($source));
        self::assertSame($types, $this->readBack($output));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function kept(): array
    {
        return [
            'CC-9715' => ["*[A]: x\n\n***\n\nA\n\n***\n", "---\n\n" . self::A . "\n\n---\n"],
            'a missing closing fence' => ["***\n\nk: b\n", "---\n\nk: b\n"],
            'a missing closing fence of pluses' => ["+++\nk = b\n", "+++\nk = b\n"],
            'text behind the closing pluses' => ["+++\nk = b\n+++ c\n", "+++\nk = b\n+++ c\n"],
            'text behind the opening pluses' => ["+++ c\nk = b\n+++\n", "+++ c\nk = b\n+++\n"],
            'a second break right behind the first' => ["***\n\n***\n\nk: b\n\n***\n", "---\n\n---\n\nk: b\n\n---\n"],
            'a break inside the text' => ["k: b\n\n***\n\nk: b\n\n***\n", "k: b\n\n---\n\nk: b\n\n---\n"],
            'real frontmatter' => [
                "---\nk: b\n---\n\n***\n\nk: b\n\n***\n",
                "---\nk: b\n---\n\n---\n\nk: b\n\n---\n",
            ],
            'real frontmatter and a definition' => [
                "---\nk: b\n---\n\n*[A]: x\n\n+++\nA\n+++\n",
                "---\nk: b\n---\n\n+++\n" . self::A . "\n+++\n",
            ],
        ];
    }

    #[DataProvider('kept')]
    public function testAnyOtherStartIsWrittenAsBefore(string $source, string $output): void
    {
        self::assertSame($output, $this->written($source));
    }

    public function testTheStartIsGuardedWhereAProfileLeavesTheFrontmatterOut(): void
    {
        $tree = Carve::parse("---\na: 1\n---\n\n+++\nk = b\n+++\n");
        $result = (new MarkdownExporter())->export($tree, new Options(profile: RenderProfile::Comment));

        self::assertSame("\\+++\nk = b\n+++\n", $result->output);
    }

    /**
     * No text of a generated document moves into a metadata block, and no other document changes its first line.
     */
    public function testNoGeneratedTextDisappears(): void
    {
        $parts = ["***\n", "+++\n", "*[A]: x\n", "---yaml\nq: 1\n---\n", "k: A\n", "A\n", "+++\nk = A\n+++\n"];
        $lost = [];
        for ($n = 0; $n < 7 ** 4; $n++) {
            $source = '';
            for ($rest = $n, $i = 0; $i < 4; $i++, $rest = intdiv($rest, 7)) {
                $source .= ($i === 0 ? '' : "\n") . $parts[$rest % 7];
            }
            $tree = Carve::parse($source);
            $real = $tree->children[0]->type()->value === 'frontmatter';
            $output = (new MarkdownExporter())->export($tree)->output;
            // The first line decides whether an import looks for frontmatter at all.
            if (!$real && preg_match('/^(?:---|\+\+\+)/', $output) === 1 && in_array('frontmatter', $this->readBack($output), true)) {
                $lost[] = $source;
            }
        }
        self::assertSame([], $lost);
    }

    private function written(string $source): string
    {
        return (new MarkdownExporter())->export(Carve::parse($source))->output;
    }

    /**
     * @return list<string>
     */
    private function readBack(string $markdown): array
    {
        $types = [];
        foreach (Carve::importDocument($markdown, ...Opts::import(['from' => 'gfm']))->tree->children as $block) {
            $types[] = $block->type()->value;
        }

        return $types;
    }
}
