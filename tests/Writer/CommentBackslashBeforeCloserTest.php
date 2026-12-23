<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-059: a comment that ends a title or label in a backslash keeps the space before the closer (carve 8514).
 */
final class CommentBackslashBeforeCloserTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function provideSources(): array
    {
        return [
            'div title' => ["::: \"a %% b\\ \"\nx\n:::\n"],
            'title with a class' => ["::: tip \"a %% b\\ \"\nx\n:::\n"],
            'comment alone' => ["::: \"%% \\ \"\nx\n:::\n"],
            'three backslashes' => ["::: \"a %% b\\\\\\ \"\nx\n:::\n"],
            'two backslashes' => ["::: \"a %% b\\\\\"\nx\n:::\n"],
            'title before a label' => ["> ::: \"a %% b\\ \" [g]\n> x\n> :::\n"],
            'label of a leaf extension' => ["::a[x %% b\\ ]\n"],
        ];
    }

    #[DataProvider('provideSources')]
    public function testKeepsTheSpace(string $source): void
    {
        foreach ([Carve::formatWithDiagnostics($source), Carve::writeWithDiagnostics(Carve::parse($source))] as $result) {
            $this->assertSame($source, $result->source);
            $this->assertSame([], $result->diagnostics);
        }
    }
}
