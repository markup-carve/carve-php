<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use Generator;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The after side of a diff is the ordinary render, on the readonly path and with a registered document transform.
 */
final class DiffRenderPaths8736Test extends TestCase
{
    /**
     * @var array<string, string>
     */
    private const FILES = [
        'notes' => "::: footnotes \"Title\" [Label]\nIntro\n:::\n",
        'nest' => "first\n\n{{ notes }}\n",
        'heading' => "## Inner\n\ntext\n",
        'note' => "[^i]: inner\n\nz[^i]\n",
    ];

    /**
     * @var string
     */
    private const NOTE = "\n\n[^1]: note";

    /**
     * @return \Generator<string, array{string, bool}>
     */
    public static function documents(): Generator
    {
        $documents = [
            'directive' => "a[^1]\n\n::: footnotes\n:::\n\nb" . self::NOTE,
            'directive with a body, title and label' => "a[^1]\n\n::: footnotes \"Title\" [Label]\nIntro[^1]\n\n- x\n:::\n\nb" . self::NOTE,
            'directive under a heading' => "# H\n\na[^1]\n\n## I\n\n::: footnotes\nIntro\n:::\n\nb" . self::NOTE,
            'second directive' => "a[^1]\n\n::: footnotes\n:::\n\n::: footnotes\nplain\n:::" . self::NOTE,
            'directive without notes' => "a\n\n::: footnotes\nplain\n:::",
            'directive in a quote' => "a[^1]\n\n> ::: footnotes\n> x\n> :::\n\nb" . self::NOTE,
            'included directive' => "a[^1]\n\n{{ notes }}\n\nb" . self::NOTE,
            'nested include' => "# H\n\na[^1]\n\n{{ nest }}\n\nb" . self::NOTE,
            'included heading' => "# H\n\n{{ heading }}\n\nb",
            'included note' => "a [^i]\n\n{{ note }}\n\nb",
            'included note twice' => "{{ note }}\n\n{{ note }}\n\nb[^1]" . self::NOTE,
        ];
        foreach ($documents as $name => $source) {
            yield $name . ', readonly path' => [$source, false];
            yield $name . ', document transform' => [$source, true];
        }
    }

    #[DataProvider('documents')]
    public function testAnEditAroundTheDocument(string $source, bool $transform): void
    {
        foreach ([false, true] as $sections) {
            $options = $this->options($transform, sections: $sections);
            $this->assertAfterSide("edit me\n\n" . $source, "edit n me\n\n" . $source, $options);
            $this->assertAfterSide($source . "\n\nedit me", $source . "\n\nedit n me", $options);
        }
    }

    /**
     * @return \Generator<string, array{bool}>
     */
    public static function paths(): Generator
    {
        yield 'readonly path' => [false];
        yield 'document transform' => [true];
    }

    #[DataProvider('paths')]
    public function testDefinitionsWriteTheTemplatesOfTheRender(bool $transform): void
    {
        $source = "---yaml\na: 1\n---\n\n*[A]: aa\n\n*[B]: bb\n\n{\$s}: ss\n\nA B\n\n---yaml\nb: 1\n---";

        $this->assertAfterSide($source . "\n\nedit me", $source . "\n\nedit n me", $this->options($transform, roundtrip: true));
        $twice = "---yaml\na: 1\n---\n\n%s\n\n---yaml\na: 1\n---";
        $this->assertAfterSide(sprintf($twice, 'edit me'), sprintf($twice, 'edit n me'), $this->options($transform, roundtrip: true));
    }

    #[DataProvider('paths')]
    public function testOnlyOneTreePlacesTheNotes(bool $transform): void
    {
        $behind = $this->parse("a[^1]\n\nb" . self::NOTE);
        $placed = $this->parse("a[^1]\n\n::: footnotes\n:::\n\nb" . self::NOTE);
        $pattern = '~<%s class="carve-diff">\s*<section role.*</%1$s>\n<p>b</p>\n<%s class="carve-diff">\s*<section~s';

        self::assertMatchesRegularExpression(
            sprintf($pattern, 'ins', 'del'),
            Carve::renderDiff($behind, $placed, $this->options($transform)),
        );
        self::assertMatchesRegularExpression(
            sprintf($pattern, 'del', 'ins'),
            Carve::renderDiff($placed, $behind, $this->options($transform)),
        );
    }

    #[DataProvider('paths')]
    public function testAShiftedGeneratedIdMakesNoChangeOfTheNotes(bool $transform): void
    {
        $sources = [
            "a[^1]\n\n::: footnotes \"Notes\"\n:::\n\n[^1]: note",
            "a[^1]\n\n[^1]: x\n\n  ::: tip \"Inside\"\n  note\n  :::",
            "a[^1] b[^1]\n\n::: footnotes \"Notes\"\n:::\n\n[^1]: x\n\n  ::: tip \"Inside\"\n  note\n  :::",
        ];
        foreach ($sources as $source) {
            $next = $this->parse("::: note \"New\"\nx\n:::\n\n" . $source);
            $html = Carve::renderDiff($this->parse($source), $next, $this->options($transform));
            $behind = strstr($html, "</ins>\n");

            self::assertSame(1, substr_count($html, '<ins'), $html);
            self::assertStringNotContainsString('<del', $html);
            self::assertIsString($behind);
            self::assertStringEndsWith(substr($behind, strlen("</ins>\n")), Carve::render($next, $this->options($transform)));
        }
    }

    #[DataProvider('paths')]
    public function testAnAuthoredNumberedTargetIsAChangeOfTheNotes(bool $transform): void
    {
        $sources = [
            "a[^1]\n\n[^1]: [x](#part-%d)",
            "a[^1]\n\n[^1]: n [x]{#part-%d}",
            "a[^1]\n\n::: footnotes \"T [x](#part-%d)\"\n:::" . self::NOTE,
        ];
        foreach ($sources as $source) {
            $html = Carve::renderDiff(
                $this->parse(sprintf($source, 1)),
                $this->parse(sprintf($source, 2)),
                $this->options($transform),
            );

            self::assertMatchesRegularExpression('~<del class="carve-diff">\s*<section~', $html);
            self::assertMatchesRegularExpression('~<ins class="carve-diff">\s*<section~', $html);
        }
    }

    #[DataProvider('paths')]
    public function testInsertedFrontmatterIsNoLossInAStrictProfile(bool $transform): void
    {
        foreach ([RenderProfile::Comment, RenderProfile::Minimal] as $profile) {
            $options = $this->options($transform, roundtrip: true, strictLosses: true, profile: $profile);
            $next = $this->parse("x\n\n---yaml\na: 1\n---\n\ny");
            $html = Carve::renderDiff($this->parse("x\n\ny"), $next, $options);

            self::assertSame(1, substr_count($html, '<ins'), $html);
            self::assertStringContainsString("---yaml\na: 1\n---", $html);
            self::assertStringContainsString("---yaml\na: 1\n---", Carve::render($next, $options));
        }
    }

    private function assertAfterSide(string $before, string $after, Options $options): void
    {
        $next = $this->parse($after);
        $html = Carve::renderDiff($this->parse($before), $next, $options);

        self::assertSame(1, substr_count($html, '<ins'), $html);
        self::assertSame(Carve::render($next, $options), str_replace(['<ins class="carve-diff">', '</ins>'], '', $html));
    }

    private function options(
        bool $transform,
        bool $sections = true,
        bool $roundtrip = false,
        bool $strictLosses = false,
        RenderProfile $profile = RenderProfile::Full,
    ): Options {
        $same = new ExtensionDefinition('org.example.same', '1.0', documentTransform: static fn (Document $doc): Document => $doc);

        return new Options(
            profile: $profile,
            sections: $sections,
            roundtrip: $roundtrip,
            strictLosses: $strictLosses,
            extensions: $transform ? [$same] : [],
        );
    }

    private function parse(string $source): Document
    {
        return Carve::parse($source, new Options(includes: new Includes(
            static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse(self::FILES[$request->path], $request->path),
        )));
    }
}
