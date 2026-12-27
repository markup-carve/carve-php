<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-H-165: under `roundtrip` a profile without `span` writes a snippet copy as its text, in a diff as in a render.
 */
final class DiffSnippetProfileTest extends TestCase
{
    /**
     * @return array<string, array{string, \MarkupCarve\Carve\Option\RenderProfile, string}>
     */
    public static function copies(): array
    {
        return [
            'comment' => ['a *one*', RenderProfile::Comment, 'a one'],
            'minimal' => ['a *one*', RenderProfile::Minimal, 'a one'],
            'one element' => ['*one*', RenderProfile::Comment, '<strong>one</strong>'],
            'a profile with span' => ['a *one*', RenderProfile::Article, 'a <strong>one</strong>'],
        ];
    }

    #[DataProvider('copies')]
    public function testACopyHasTheFormTheProfileWrites(string $definition, RenderProfile $profile, string $copy): void
    {
        $source = "{\$s}: $definition\n\n";
        $html = Carve::renderDiff(
            Carve::parse($source . "q {{ \$s }} r\n"),
            Carve::parse($source . "n q {{ \$s }} r\n"),
            new Options(profile: $profile, roundtrip: true),
        );

        self::assertStringEndsWith('<p><ins class="carve-diff">n </ins>q ' . $copy . ' r</p>', $html);
    }

    public function testACopyKeepsItsElementsWithoutRoundtrip(): void
    {
        $source = "{\$s}: a *one*\n\n";
        $html = Carve::renderDiff(
            Carve::parse($source . "q {{ \$s }} r\n"),
            Carve::parse($source . "n q {{ \$s }} r\n"),
            new Options(profile: RenderProfile::Comment),
        );

        self::assertSame('<p><ins class="carve-diff">n </ins>q a <strong>one</strong> r</p>', $html);
    }
}
