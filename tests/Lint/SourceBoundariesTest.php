<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class SourceBoundariesTest extends TestCase
{
    public function testOuterCandidateEndsAtFirstParsedDelimiter(): void
    {
        foreach (['[]{a}', '[]{.c}', '[]{k="}"}', '[x](u(v)){a}'] as $inner) {
            $source = '[]{' . $inner;
            foreach (['', '}', '{b}}'] as $tail) {
                $this->assertSame([['inline-attribute-as-text', 2, strlen($source), '/children/0']], $this->entries($source . $tail));
            }
        }
        $this->assertSame([], $this->entries('[]{k="[]{a}"}'));
    }

    public function testReferenceAttributeIsOpaqueAndLongRunsKeepTheFirstCloser(): void
    {
        $this->assertSame([], $this->entries("[x][k]{a=\"]()[\"}\n]{#?}\n\n[k]: u"));
        $source = '[]{[]' . str_repeat('{a}', 4096);
        $this->assertSame([['inline-attribute-as-text', 2, 8, '/children/0']], $this->entries($source));
    }

    public function testClaimedContainersKeepSourceOwnership(): void
    {
        $this->assertSame([
            ['unclosed-container-fence', 8, 19, '/children/0/slots/tabs/0'],
            ['colon-fence-length-mismatch', 20, 23, '/children/0'],
        ], $this->entries(":::tabs\n::::tab \"a\"\n:::", 'carve.tabs'));
        $this->assertSame([
            ['unclosed-container-fence', 0, 15, '/children/0'],
            ['colon-fence-length-mismatch', 12, 15, '/children/0/slots/body/0'],
            ['unclosed-container-fence', 12, 15, '/children/0/slots/body/0'],
        ], $this->entries("::::details\n:::", 'carve.details'));
        $this->assertSame([], $this->entries(":::details\n{:en}\n::::details\n::::\n:::", 'carve.details'));
        $this->assertSame([], $this->entries("::::details\n:::\ntext\n:::\n::::", 'carve.details'));
        $this->assertSame([
            ['definition-in-container', 11, 15, '/children/0/slots/body/0'],
        ], $this->entries(":::details\n[k]: u\n:::", 'carve.details'));
    }

    public function testClaimedPanelUsesItsFenceCaption(): void
    {
        foreach (['img' => 'carve.imgFence.img', 'math' => 'carve.mathBlock'] as $name => $extension) {
            $source = ":::figure\n```" . $name . "\n```\n^ #\n:::";
            $this->assertSame([
                ['figure-group-panel-number', 10, strlen($source) - 4, '/children/0/children/0'],
            ], $this->entries($source, $extension));
            $this->assertSame([], $this->entries(str_replace('#', 'Caption', $source), $extension));
            $this->assertSame('figure-group-empty', $this->entries(str_replace("^ #\n", '', $source), $extension)[0][0]);
        }
    }

    public function testUnexpandedCaptionKeepsReferenceText(): void
    {
        $source = "{{ b @code }}\n^ </#a>";
        $this->assertSame("<p>{{ b @code }}</p>\n<p>&lt;/#a&gt;</p>", Carve::render($source));
        $this->assertStringContainsString('<p>A &amp; B</p>', Carve::render("{#a}\n= A & B\n\n" . $source));
    }

    public function testUnclosedCommentDropsOnlyTrailingBlanks(): void
    {
        foreach (["\n", " \t\n\n", "\n  \n"] as $blanks) {
            $source = "::: |\n%%%\n" . $blanks . ':::';
            $comment = Carve::parse($source)->children[0]->children[0];
            $this->assertSame('', $comment->value);
            $this->assertSame(9, $comment->pos->endOffset);
            $this->assertSame([['unclosed-comment-fence', 6, 9, '/children/0/children/0']], $this->entries($source));
        }
        $this->assertSame("a\n\nb\n", Carve::parse("::: |\n%%%\na\n\nb\n\n%%%\n:::")->children[0]->children[0]->value);
    }

    /**
     * @return list<array{string, int|null, int|null, string|null}>
     */
    private function entries(string $source, ?string $extension = null): array
    {
        return array_map(
            static fn (Diagnostic $d): array => [$d->code->value, $d->range?->startOffset, $d->range?->endOffset, $d->path],
            Carve::lint($source, $extension === null ? null : Opts::of(['extensions' => [$extension]])),
        );
    }
}
