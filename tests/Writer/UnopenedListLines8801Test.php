<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * C2-B-067 (carve#8801): a line comment behind a blank line of a term is an entry of the open list, so the entries below
 * it keep their escapes and are not reported.
 */
#[Group('writer')]
final class UnopenedListLines8801Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function texts(): array
    {
        return [
            'strong' => ['*z*', '\*z*'],
            'note' => ['^[n]', '^\[n]'],
            'link' => ['[a](u)', '\[a](u)'],
        ];
    }

    #[DataProvider('texts')]
    public function testDescriptionBehindTheCommentKeepsItsEscape(string $text, string $escaped): void
    {
        $this->assertWritten(
            [['type' => 'definition_list', 'children' => [$this->commentedTerm(), $this->description($text)]]],
            ":: a\n\n%% c\n: $escaped\n",
            ['/0/0/2', '/0/0/3'],
        );
    }

    #[DataProvider('texts')]
    public function testParagraphBehindTheListKeepsItsEscape(string $text, string $escaped): void
    {
        $this->assertWritten(
            [['type' => 'definition_list', 'children' => [$this->commentedTerm()]], $this->paragraph($text)],
            ":: a\n\n%% c\n\n$escaped\n",
            ['/0/0/2', '/0/0/3'],
        );
    }

    public function testTextBehindTheCommentEndsTheList(): void
    {
        $term = $this->commentedTerm(['type' => 'soft_break'], ['type' => 'text', 'value' => 'b']);
        $this->assertWritten(
            [['type' => 'definition_list', 'children' => [$term, $this->description('*z*')]]],
            ":: a\n\n%% c\n   b\n: \\*z*\n",
            ['/0/0/2', '/0/0/3', '/0/1'],
        );
    }

    public function testBreakThatOpensTheDescriptionBehindTheCommentKeepsTheListOpen(): void
    {
        $break = ['type' => 'soft_break'];
        $entry = $this->description('*z*');
        array_unshift($entry['children'][0]['children'], $break);
        $this->assertWritten(
            [['type' => 'definition_list', 'children' => [$this->commentedTerm(), $entry]]],
            ":: a\n\n%% c\n: \\*z*\n",
            ['/0/0/2', '/0/0/3', '/0/1/0/0'],
        );
    }

    /**
     * @param array<string, mixed> ...$more
     *
     * @return array<string, mixed>
     */
    private function commentedTerm(array ...$more): array
    {
        $break = ['type' => 'soft_break'];
        $comment = ['type' => 'comment', 'form' => 'line', 'value' => 'c'];

        return ['type' => 'definition_term', 'children' => [['type' => 'text', 'value' => 'a'], $break, $break, $comment, ...$more]];
    }

    /**
     * @return array<string, mixed>
     */
    private function description(string $text): array
    {
        return ['type' => 'definition_description', 'children' => [$this->paragraph($text)]];
    }

    /**
     * @return array<string, mixed>
     */
    private function paragraph(string $text): array
    {
        return ['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => $text]]];
    }

    /**
     * @param list<array<string, mixed>> $blocks
     * @param string $source
     * @param list<string> $lost The paths without their `children` steps.
     */
    private function assertWritten(array $blocks, string $source, array $lost): void
    {
        $tree = json_encode(['type' => 'document', 'astVersion' => '3.0', 'children' => $blocks], JSON_THROW_ON_ERROR);
        $written = Carve::writeWithDiagnostics(Carve::decodeTree($tree));
        $paths = array_map(static fn ($loss): string => str_replace('/children', '', (string)$loss->path), $written->diagnostics);

        $this->assertSame($source, $written->source);
        $this->assertSame($lost, $paths);
    }
}
