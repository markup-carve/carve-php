<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveRenderError;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Import\ImportResult;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A Markdown or GFM file with a byte-order mark reads as the file without it.
 */
final class ByteOrderMarkTest extends TestCase
{
    /**
     * @var string
     */
    private const MARK = "\u{FEFF}";

    /**
     * @return array<string, array{0: string}>
     */
    public static function inputs(): array
    {
        return [
            'a task list' => ["- [x] done\n- [ ] open\n"],
            'a note' => ["> [!NOTE]\n> b\n"],
            'an autolink' => ["Go to <https://e.com/a> now.\n"],
            'raw HTML' => ["a <b>c</b>\n"],
            'an HTML block' => ["<div>\n\nx\n\n</div>\n"],
            'a comment' => ["<!-- a -->\n\ntext\n"],
            'a heading' => ["# h\n\ntext\n"],
            'an abbreviation' => ["*[HTML]: Hyper Text\n\nHTML\n"],
            'a link definition' => ["[r]: /u\n\n[r]\n"],
            'a footnote' => ["[^1]: note\n\na[^1]\n"],
            'fence options' => ["~~~js {1}\nx\n~~~\n"],
            'glued fence options' => ["```js{1}\nx\n```\n"],
            'a fence with a loss' => ["```js title\nx\n```\n"],
            'a table with a loss' => ["| a |\n|---|\n| ß | https://e.org/a\\|b | 3 |\n"],
            'a table the direct reader takes' => ["| a |\n|---|\n| `b` |\n"],
            'frontmatter' => ["---\ntitle: x\n---\n\n```js title\nx\n```\n"],
            'a thematic break' => ["---\na\n"],
            'CRLF' => ["> [!TIP]\r\n> b\r\n"],
            'nothing' => [''],
        ];
    }

    #[DataProvider('inputs')]
    public function testReadsAsTheFileWithoutIt(string $input): void
    {
        foreach (['gfm', 'markdown'] as $from) {
            $plain = $this->read($input, $from);
            $marked = $this->read(self::MARK . $input, $from);
            $this->assertSame($plain->source, $marked->source, $from);
            $this->assertEquals($plain->tree, $marked->tree, $from);
            $this->assertSame($this->entries($plain, 3), $this->entries($marked, 0), $from);
        }
    }

    public function testTheErrorOfAStrictImportCountsTheMark(): void
    {
        $input = self::MARK . "| a |\n|---|\n| 1 | 2 |\n";
        try {
            $this->read($input, 'gfm', ['strictLosses' => true]);
        } catch (CarveRenderError $error) {
            $range = $error->diagnostics[0]->range;
            $this->assertNotNull($range);
            $this->assertSame('| 1 | 2 |', substr($input, $range->startOffset, $range->endOffset - $range->startOffset));

            return;
        }
        $this->fail('the import did not refuse');
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function texts(): array
    {
        return [
            'a heading' => [self::MARK . self::MARK . "# h\n", self::MARK . '# h'],
            'a frontmatter fence' => [self::MARK . self::MARK . "+++\n", self::MARK . '+++'],
            'a third mark' => [self::MARK . self::MARK . self::MARK . "a\n", self::MARK . self::MARK . 'a'],
        ];
    }

    #[DataProvider('texts')]
    public function testASecondMarkIsText(string $input, string $text): void
    {
        foreach (['gfm', 'markdown'] as $from) {
            $tree = $this->read($input, $from)->tree;
            $this->assertEquals(Carve::parse("\n" . $text . "\n", positions: false)->children, $tree->children, $from);
        }
    }

    public function testAMarkBehindTheFrontmatterIsText(): void
    {
        foreach (['', self::MARK] as $mark) {
            $source = $this->read($mark . "---\nt: 1\n---\n" . self::MARK . "# h\n", 'gfm')->source;
            $this->assertSame("---\nt: 1\n---\n\n" . self::MARK . "# h\n", $source);
        }
    }

    /**
     * @param string $input
     * @param string $from
     * @param array<string, mixed> $options
     */
    private function read(string $input, string $from, array $options = []): ImportResult
    {
        return Carve::importDocument($input, ...Opts::import(['from' => $from] + $options));
    }

    /**
     * @return array<array<mixed>>
     */
    private function entries(ImportResult $result, int $moved): array
    {
        return array_map(static function (Diagnostic $d) use ($moved): array {
            $entry = $d->jsonSerialize();
            if ($d->range !== null) {
                $entry['range'] = ['startOffset' => $d->range->startOffset + $moved, 'endOffset' => $d->range->endOffset + $moved];
            }

            return $entry;
        }, $result->diagnostics);
    }
}
