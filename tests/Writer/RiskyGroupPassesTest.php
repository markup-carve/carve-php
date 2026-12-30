<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Writer\TextWriteContext;
use MarkupCarve\Carve\Writer\WriteSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A paragraph with round risk (C2-W-088) takes its own pass and leaves the other groups their local form.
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
            'an opener beside an escaped bracket' => ["{ [a\\]b](u)\n", "\\{ [a\\]b](u)\n"],
        ];
    }

    #[DataProvider('repaired')]
    public function testPassesAGroupThatMayTakeMore(string $group, string $written): void
    {
        $session = new WriteSession(new TextWriteContext());

        self::assertSame($written . "\n" . self::RISKY, $session->format($group . "\n" . self::RISKY));
    }
}
