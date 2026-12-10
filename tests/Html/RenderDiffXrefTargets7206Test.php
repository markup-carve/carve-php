<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Generated\Option\RenderProfile;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Snippet\Expander;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#7206 (C2-H-086, C2-H-165, C2-H-201, C2-H-219): a diff fragment reads the targets of its whole tree, so a
 * resolved cross-reference writes its label, or its key past the budget, and never its source.
 */
final class RenderDiffXrefTargets7206Test extends TestCase
{
    /**
     * @var string
     */
    private const BEFORE = "{#h}\n= ABC\n\nx\n";

    /**
     * @var string
     */
    private const AFTER = "{#h}\n= ABC\n\n</#h> </#h>\n";

    /**
     * @return array<string, array{0: \MarkupCarve\Carve\Generated\Option\RenderProfile, 1: int|null, 2: string}>
     */
    public static function cases(): array
    {
        $full = static fn (string $ref): string => "<section id=\"h\">\n  <h1>ABC</h1>\n  <p>"
            . '<ins class="carve-diff"><a href="#h">' . $ref . '</a></ins><del class="carve-diff">x</del>'
            . '<ins class="carve-diff"> </ins><ins class="carve-diff"><a href="#h">' . $ref . "</a></ins></p>\n</section>";
        $comment = static fn (string $ref): string => "<p># ABC</p>\n<p><ins class=\"carve-diff\">" . $ref
            . '</ins><del class="carve-diff">x</del><ins class="carve-diff"> </ins><ins class="carve-diff">' . $ref . '</ins></p>';

        return [
            'comment within the budget' => [RenderProfile::Comment, null, $comment('ABC')],
            'comment, label fits each fragment' => [RenderProfile::Comment, 3, $comment('ABC')],
            'comment past the budget' => [RenderProfile::Comment, 2, $comment('h')],
            'full, label fits each fragment' => [RenderProfile::Full, 3, $full('ABC')],
            'full past the budget' => [RenderProfile::Full, 2, $full('h')],
        ];
    }

    #[DataProvider('cases')]
    public function testResolvedCrossReferenceIsNeverItsSource(RenderProfile $profile, ?int $limit, string $html): void
    {
        Expander::$testLimits = $limit === null ? null : ['derivedTextBytes' => $limit];
        try {
            $diff = Carve::renderDiff(Carve::parse(self::BEFORE), Carve::parse(self::AFTER), new Options(profile: $profile));
        } finally {
            Expander::$testLimits = null;
        }

        $this->assertSame($html, $diff);
    }

    public function testDeletedCrossReferenceWritesItsLabel(): void
    {
        $diff = Carve::renderDiff(
            Carve::parse("{#h}\n= ABC\n\n</#h> y\n"),
            Carve::parse("{#h}\n= ABC\n\nx\n"),
            new Options(profile: RenderProfile::Comment),
        );

        $this->assertSame(
            "<p># ABC</p>\n<p><del class=\"carve-diff\">ABC</del><del class=\"carve-diff\"> y</del><ins class=\"carve-diff\">x</ins></p>",
            $diff,
        );
    }

    public function testUnchangedTreeWritesTheLabel(): void
    {
        $doc = "{#h}\n= ABC\n\n</#h> y\n";
        $options = new Options(profile: RenderProfile::Comment);

        $this->assertSame(Carve::render($doc, $options), Carve::renderDiff(Carve::parse($doc), Carve::parse($doc), $options));
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function engineCases(): array
    {
        return [
            'cross-reference' => [
                self::AFTER,
                'full',
                "<section id=\"h\">\n  <h1>ABC</h1>\n  <p><ins class=\"carve-diff\"><a href=\"#h\">ABC</a></ins>"
                . '<del class="carve-diff">x</del><ins class="carve-diff"> </ins>'
                . "<ins class=\"carve-diff\"><a href=\"#h\">ABC</a></ins></p>\n</section>",
            ],
            'cross-reference, comment' => [
                self::AFTER,
                'comment',
                "<p># ABC</p>\n<p><ins class=\"carve-diff\">ABC</ins><del class=\"carve-diff\">x</del>"
                . '<ins class="carve-diff"> </ins><ins class="carve-diff">ABC</ins></p>',
            ],
            'heading reference link' => [
                "{#h}\n= ABC\n\n[ABC][] y\n",
                'full',
                "<section id=\"h\">\n  <h1>ABC</h1>\n  <p><ins class=\"carve-diff\"><a href=\"#h\">ABC</a></ins>"
                . "<del class=\"carve-diff\">x</del><ins class=\"carve-diff\"> y</ins></p>\n</section>",
            ],
        ];
    }

    /**
     * The engine path, which the typed diff falls back to, renders each fragment through a resolve of its own.
     */
    #[DataProvider('engineCases')]
    public function testEngineFragmentKeepsTheTargetsOfItsView(string $after, string $profile, string $html): void
    {
        $diff = Engine::renderDiff(
            TypedSources::internal(Carve::parse(self::BEFORE)),
            TypedSources::internal(Carve::parse($after)),
            ['profile' => $profile],
        );

        $this->assertSame($html, $diff);
    }
}
