<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Writer\TextWriteContext;
use MarkupCarve\Carve\Writer\WriteSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A paragraph with round risk (C2-W-088) takes its own pass and leaves the other groups their local form. No group's
 * written form depends on the groups beside it.
 */
final class RiskyGroupPassesTest extends TestCase
{
    /**
     * @var string
     */
    private const RISKY = "*a*: [x](u)\n";

    /**
     * @return array<string, array{string}>
     */
    public static function localForms(): array
    {
        return [
            'a quote and an ellipsis as typed' => ["- it\\'s \\\"typed\\\" \\... %d\n"],
            'a caret in a code span' => ["- the mark `^` opens a note %d\n"],
            'an escaped brace in a code span' => ["- write `\\{` and it\\'s %d\n"],
        ];
    }

    #[DataProvider('localForms')]
    public function testPassesOnlyTheRiskyGroup(string $group): void
    {
        $source = '';
        for ($at = 0; $at < 40; $at++) {
            $source .= sprintf($group, $at) . "\ntext\n\n";
        }
        $source .= self::RISKY;
        $session = new WriteSession(new TextWriteContext());

        self::assertSame($source, $session->format($source));
        self::assertSame(1, $session->groupPassesRun);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function repaired(): array
    {
        return [
            'a span that holds its own mark as text' => ["*/:a: */*\n", "{*/:a: */*}\n"],
            'a span that holds its own mark in a list' => ["- /*b /*/\n", "- {/*b /*/}\n"],
            'a mark that a link keeps from the span' => ["*/a */* *[t *](u)*\n", "{*/a */*} *[t *](u)*\n"],
            'a run of marks before a quote' => ["*x**\"*\n", "*x**\"*\n"],
            'an opener beside an escaped bracket' => ["{ [a\\]b](u)\n", "\\{ [a\\]b](u)\n"],
            'a tag opener the plan escapes' => ["</b/\n", "</b/\n"],
            'a definition line that a div holds as text' => ["::: box\n\\*[L]: H\n:::\n", "::: box\n*[L]: H\n:::\n"],
            'an escaped line that would hide a heading' => ["\\::: note\n# >  x\n\\:::\n", "\\::: note\n\\# >  x\n\\:::\n"],
        ];
    }

    #[DataProvider('repaired')]
    public function testWritesAGroupTheSameBesideAnyOther(string $group, string $written): void
    {
        $others = [
            self::RISKY, "text\n", "-\n", "`^`\n", "`\\{`\n", "x ^ y\n", "\\{#x}\n", "\\\\\n", "[](\n", "*/x */*`\\{`\n",
            "a \\[b\n",
            "`\\{`\n\n-\n",
            "\\{#x}\n\n`^`\n", "[](\n\n/a / b/\n",
        ];
        self::assertSame($written, $this->format($group));
        foreach ($others as $other) {
            $alone = $this->format($other);

            self::assertSame($written . "\n" . $alone, $this->format($group . "\n" . $other), $other);
            self::assertSame($alone . "\n" . $written, $this->format($other . "\n" . $group), $other);
        }
    }

    public function testWritesUnsettledGroupsBesideABraceGroup(): void
    {
        self::assertSame("{*/:a: */*} ^\n\n\\{#x}\n\n`^`\n", $this->format("*/:a: */* ^\n\n\\{#x}\n\n`^`\n"));
        self::assertSame("`\\{`\n\n{*/: */*}`\\{`\n\n-\n", $this->format("`\\{`\n\n*/: */*`\\{`\n\n-\n"));
    }

    private function format(string $source): string
    {
        return (new WriteSession(new TextWriteContext()))->format($source);
    }
}
