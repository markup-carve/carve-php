<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveInputError;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Extension\DocumentTransform;
use MarkupCarve\Carve\Extension\Navigation;
use MarkupCarve\Carve\Generated\Option\RenderProfile;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Html\Typed\ReadonlyHtml;
use MarkupCarve\Carve\Html\Typed\ReadonlyTransforms;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\RenderResult;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-X-053 to C2-X-055: a view a document transform changed renders on readonly nodes as the engine renders it, and a
 * parse past the profile's length bound is refused there as the engine refuses it (C2-H-163).
 */
final class ReadonlyChangedViewTest extends TestCase
{
    public function testAParsePastTheProfileLimitIsRefusedOnTheReadonlyPath(): void
    {
        $doc = Carve::parse(str_repeat('a', 10001) . "\n");
        $options = new Options(profile: RenderProfile::Minimal);
        try {
            (new ReadonlyHtml())->result($doc, $options);
            self::fail('no refusal');
        } catch (CarveInputError $refused) {
            self::assertSame('the source exceeds the minimal profile limit of 10000 bytes', $refused->getMessage());
        }
        // A tree without its source has no bound.
        $decoded = Carve::decodeTree(Carve::encodeTree($doc));
        self::assertNotNull((new ReadonlyHtml())->result($decoded, $options));
    }

    /**
     * @return array<string, array{string, \MarkupCarve\Carve\Generated\Options|null, string}>
     */
    public static function changedViews(): array
    {
        $headings = "# Top\n\n###### Deep\n\nSee [Top][].\n";
        $copies = "{\$s}: a [^n]\n\n{\$p}: *x*\n\n{{ \$s }} and [l {{ \$s }}](/u) {{ \$p }}\n\n{{ \$s }}\n\n[^n]: Note\n";

        return [
            'heading shift' => [$headings, new Options(headingShift: 1), 'source'],
            'heading shift, parsed' => [$headings, new Options(headingShift: 2), 'parsed'],
            'heading shift, roundtrip' => [$headings, new Options(headingShift: 1, roundtrip: true), 'source'],
            'heading shift, decoded' => [$headings, new Options(headingShift: 1), 'decoded'],
            'comment profile' => [$headings, new Options(profile: RenderProfile::Comment), 'source'],
            'comment profile with heading numbers' => [
                "# Top\n\n###### Deep\n",
                Opts::render(['profile' => 'comment', 'extensions' => [Navigation::headingNumbers()]])[0],
                'source',
            ],
            'decoded tree' => ["Text with *strong*.\n\n- item\n", new Options(), 'decoded'],
            'decoded tree with other heading ids' => [$headings, Opts::render(['headingIds' => 'lower'])[0], 'decoded'],
            'unresolved include' => ["{{ part.crv }}\n\nText.\n", new Options(), 'source'],
            'unresolved include, parsed' => ["{{ part.crv @lines:\"1-2\" }}\n\nText.\n", new Options(), 'parsed'],
            'unresolved include, decoded' => ["{{ part.crv }}\n\nText.\n", new Options(), 'decoded'],
            'copies with a note mark under roundtrip' => [$copies, new Options(roundtrip: true), 'source'],
            'copies with a note mark under roundtrip, parsed' => [$copies, new Options(roundtrip: true), 'parsed'],
            'copies with a note mark under roundtrip, decoded' => [$copies, new Options(roundtrip: true), 'decoded'],
            'parse with a captioned block under sourceLines' => [
                "{.line-numbers data-line-start=42}\n```php\n\$a = 1;\n```\n^ The app.\n",
                new Options(sourceLines: true),
                'parsed',
            ],
        ];
    }

    #[DataProvider('changedViews')]
    public function testAChangedViewRendersAsTheEngineRendersIt(string $source, ?Options $options, string $form): void
    {
        $input = match ($form) {
            'source' => $source,
            'parsed' => Carve::parse($source),
            default => Carve::decodeTree(Carve::encodeTree(Carve::parse($source))),
        };
        $readonly = (new ReadonlyTransforms())->of($input, [self::append()], $options, null);
        self::assertNotNull($readonly);
        $engine = Engine::renderWithDocumentTransforms(TypedSources::input($input), [self::append()], $options ?? []);
        self::assertSame(self::encoded($engine), self::encoded($readonly));
        self::assertStringContainsString('<p>After.</p>', $readonly->html);
    }

    /**
     * The view a transform gets of a snippet tree is its render view, whose copies name no origin (C2-X-053).
     */
    public function testASnippetTreeHandsOverItsViewWithoutOrigins(): void
    {
        $doc = Carve::parse("{\$s}: [^n]\n\n{{ \$s }} and {{ \$s }}.\n\n[^n]: Note\n");
        $seen = [];
        $read = static function (Document $view) use (&$seen): Document {
            $seen[] = Carve::encodeTree($view);

            return $view;
        };
        $readonly = (new ReadonlyTransforms())->of($doc, [new DocumentTransform('read', $read)], null, null);
        self::assertNotNull($readonly);
        Engine::renderWithDocumentTransforms(TypedSources::input($doc), [new DocumentTransform('read', $read)]);
        self::assertCount(2, $seen);
        self::assertSame($seen[1], $seen[0]);
        self::assertStringNotContainsString('"origin"', $seen[0]);
    }

    private static function append(): DocumentTransform
    {
        return new DocumentTransform(
            'append',
            static fn (Document $view): Document => $view->withChildren([...$view->children, new Paragraph([new Text('After.')])]),
        );
    }

    private static function encoded(RenderResult $result): string
    {
        return (string)json_encode([$result->html, $result->diagnostics, $result->suppressedDiagnostics]);
    }
}
