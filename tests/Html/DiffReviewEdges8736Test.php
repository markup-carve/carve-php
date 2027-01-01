<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use Generator;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\SnippetDefinition;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The after side of a diff at carriers, comment lines, raw HTML in notes and repeated definition objects.
 */
final class DiffReviewEdges8736Test extends TestCase
{
    /**
     * @return \Generator<string, array{string}>
     */
    public static function copies(): Generator
    {
        yield 'text' => ['a {{ $v }}' . "\n\n" . '{$v}: %s'];
        yield 'formatting' => ['a {{ $v }}' . "\n\n" . '{$v}: /%s/'];
        yield 'a link' => ['a {{ $v }}' . "\n\n" . '{$v}: [%s](/u)'];
        yield 'inside formatting' => ['a *b {{ $v }}*' . "\n\n" . '{$v}: [c /%s/]{.x}'];
    }

    #[DataProvider('copies')]
    public function testAChangedCopyKeepsItsCarrier(string $source): void
    {
        $this->assertAfterSide(sprintf($source, 'old'), sprintf($source, 'new'), new Options(roundtrip: true));
    }

    public function testCommentLinesInFrontOfAnItemAreNoBlockOfIt(): void
    {
        foreach (["- %%%% x%s\n\n  same %s", ":: t\n: %%%% x%s\n\n  same %s"] as $item) {
            $old = sprintf($item, "\n  %% y", 'old');
            $next = sprintf($item, '', 'new');
            self::assertStringContainsString('same <del', $this->assertAfterSide($old, $next, new Options()));
            self::assertStringContainsString('same <del', $this->assertAfterSide($next, $old, new Options()));
        }
    }

    /**
     * @return \Generator<string, array{string, string, int}>
     */
    public static function rawNotes(): Generator
    {
        $raw = "```=html\n  <div style=\"white-space: pre\">\n<span>text</span>\n  <b>x</b>\n</div>\n```";
        $note = "[^1]: n\n\n  " . str_replace("\n", "\n  ", $raw);
        $place = "\n\n# H\n\n## I\n\n::: footnotes\nin\n:::\n\n";

        yield 'unchanged' => ['old[^1]' . $place . $note, 'new[^1]' . $place . $note, 1];
        yield 'behind the blocks' => ["old[^1]\n\n" . $note, "new[^1]\n\n" . $note, 1];
        yield 'changed' => ['a[^1]' . $place . $note, 'a[^1]' . $place . $note . "\n\n  more", 1];
        yield 'changed behind the blocks' => ["a[^1]\n\n" . $note, "a[^1]\n\n" . $note . "\n\n  more", 1];
        yield 'placed now' => ["a[^1]\n\n# H\n\n" . $note, "a[^1]\n\n# H\n\n::: footnotes\n:::\n\n" . $note, 1];
        yield 'only the column of a raw line' => [
            'a[^1]' . $place . $note,
            'a[^1]' . $place . str_replace("\n  <span>", "\n    <span>", $note),
            1,
        ];

        yield 'another level' => [
            "old[^1]\n\n# H\n\n::: footnotes\n:::\n\n" . $note,
            "new[^1]\n\n::: footnotes\n:::\n\n" . $note,
            2,
        ];
    }

    #[DataProvider('rawNotes')]
    public function testRawHtmlInANoteKeepsItsColumn(string $old, string $next, int $deleted): void
    {
        foreach ([[], [$this->transform()]] as $extensions) {
            $html = $this->assertAfterSide($old, $next, new Options(rawHtml: true, extensions: $extensions));
            self::assertSame($deleted, substr_count($html, '<del'), $html);
        }
    }

    public function testTextLikeAnAnnotationInRawHtmlIsAChange(): void
    {
        $blocks = [
            "a[^1]\n\n[^1]: n\n\n  ```=html\n  <div title='text data-source-line=\"%s\"'>hi</div>\n  ```",
            "a[^1]\n\n[^1]: n\n\n  ```=html\n  <div data-source-line=\"%s\">hi</div>\n  ```",
            "a[^1]\n\n[^1]: n `<i data-source-line=\"%s\">hi</i>`{=html}",
        ];
        foreach ($blocks as $source) {
            foreach ([[], [$this->transform()]] as $extensions) {
                $options = new Options(rawHtml: true, extensions: $extensions);
                $html = $this->assertAfterSide(sprintf($source, 'x'), sprintf($source, 'y'), $options);
                self::assertSame(1, substr_count($html, '<del'), $html);
            }
        }
    }

    public function testOneDefinitionObjectMayStandTwiceInARun(): void
    {
        [$s, $v] = Carve::parse('{$s}: x' . "\n\n" . '{$v}: y' . "\n\na")->children;
        self::assertInstanceOf(SnippetDefinition::class, $s);
        self::assertInstanceOf(SnippetDefinition::class, $v);
        [$old, $next] = array_map(
            static fn (string $text): Document => new Document([$s, $v, $s, new Paragraph([new Text($text)])]),
            ['old', 'new'],
        );
        $options = new Options(roundtrip: true);

        self::assertSame(Carve::render($next, $options), $this->after(Carve::renderDiff($old, $next, $options)));
    }

    public function testHostedHtmlWithANulBesideRawHtmlStaysAsItIs(): void
    {
        $source = "```php\nx\n```\n\n`<i>`{=html}0`</i>`{=html} `<b>`{=html}notes`</b>`{=html}\n";
        foreach (['<q>a</q>', "<q>abc\0def</q>"] as $hosted) {
            foreach ([[], [$this->transform()]] as $extensions) {
                $options = new Options(rawHtml: true, extensions: $extensions, codeBlockRenderer: static fn (): string => $hosted);
                $doc = Carve::parse($source);
                $html = Carve::render($doc, $options);
                self::assertStringContainsString('<i>0</i> <b>notes</b>', $html);
                self::assertSame($html, Carve::renderDiff($doc, $doc, $options));
                $this->assertAfterSide($source . "\nold\n", $source . "\nnew\n", $options);
            }
        }
    }

    private function assertAfterSide(string $old, string $next, Options $options): string
    {
        $html = Carve::renderDiff(Carve::parse($old), Carve::parse($next), $options);

        self::assertSame($this->lines(Carve::render(Carve::parse($next), $options)), $this->lines($this->after($html)), $html);

        return $html;
    }

    private function after(string $html): string
    {
        return (string)preg_replace('~<del class="carve-diff">.*?</del>\n?|</?ins[^>]*>~s', '', $html);
    }

    /**
     * The generated lines without their layout, which a mark moves; lines of raw HTML keep their column.
     */
    private function lines(string $html): string
    {
        return (string)preg_replace(['~\n\s*(?=</?(?:section|hr|ol|li|p|ul|dl|dt|dd|template)\b)~', '~\n+~'], "\n", trim($html));
    }

    private function transform(): ExtensionDefinition
    {
        return new ExtensionDefinition('org.example.same', '1.0', documentTransform: static fn (Document $doc): Document => $doc);
    }
}
