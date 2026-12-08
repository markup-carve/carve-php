<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use Closure;
use MarkupCarve\Carve\Ast\Enum\ParagraphRole;
use MarkupCarve\Carve\Ast\Enum\RefForm;
use MarkupCarve\Carve\Ast\Enum\XrefNamespace;
use MarkupCarve\Carve\Ast\Generated\Abbreviation;
use MarkupCarve\Carve\Ast\Generated\AbbreviationDef;
use MarkupCarve\Carve\Ast\Generated\Caption;
use MarkupCarve\Carve\Ast\Generated\CaptionNumber;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Footnote;
use MarkupCarve\Carve\Ast\Generated\FootnoteRef;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\Image;
use MarkupCarve\Carve\Ast\Generated\InlineFootnote;
use MarkupCarve\Carve\Ast\Generated\Link;
use MarkupCarve\Carve\Ast\Generated\LinkReferenceDefinition;
use MarkupCarve\Carve\Ast\Generated\Math;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\Generated\Xref;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Extension\DocumentTransform;
use MarkupCarve\Carve\Generated\Option\HeadingIds;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Html\Typed\ReadonlyTransforms;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A view a document transform changed is resolved again on readonly nodes, as the engine resolves the transformed
 * view: note order, heading ids, caption and equation numbers, references, cross-references and abbreviations.
 */
final class ReadonlyReresolutionTest extends TestCase
{
    /**
     * @return array<string, array{string, \Closure, \MarkupCarve\Carve\Generated\Options|null}> Source, transform, options.
     */
    public static function changedViews(): array
    {
        $notes = "A[^a] and B[^b] and ^[inline].\n\n[^a]: First.\n\n[^b]: Second[^a].\n";
        $captions = "{#p1}\n![a](a.png)\n^ Figure #: one\n\n{#p2}\n![b](b.png)\n^ Figure #: two\n\nSee </#p2>.\n";

        return [
            'notes reversed' => [$notes, self::reversed(...), null],
            'notes with a new first mark' => [
                $notes, static fn (Document $v): Document => $v->withChildren([
                    new Paragraph([new Text('New'), new FootnoteRef('b', 'footnote'), new InlineFootnote([new Text('in')])]),
                    ...$v->children,
                ]), null,
            ],
            'note definition dropped' => [
                $notes, static fn (Document $v): Document => $v->withChildren(array_values(array_filter(
                    $v->children,
                    static fn (object $c): bool => !$c instanceof Footnote || $c->key !== 'a',
                ))), null,
            ],
            'caption numbers after a dropped figure' => [
                $captions, static fn (Document $v): Document => $v->withChildren(
                    array_slice($v->children, 1),
                ), null,
            ],
            'a new numbered figure and its cross-reference' => [
                $captions, static fn (Document $v): Document => $v->withChildren([
                    new Paragraph(
                        [new Image(src: 'n.png', alt: 'n')],
                        caption: new Caption([new Paragraph([new Text('Figure '), new CaptionNumber(), new Text(': new')])]),
                        attrs: new Attributes(id: 'p0'),
                        role: ParagraphRole::Image,
                    ),
                    new Paragraph([new Xref('p0', XrefNamespace::Heading)]),
                    new Paragraph([new Math(true, 'x', numberPrefix: 'Eq.')], role: ParagraphRole::Math),
                    ...$v->children,
                ]), null,
            ],
            'link definition dropped and a heading link' => [
                "# Target\n\n[x][] and [Target][].\n\n[x]: /x \"T\"\n",
                static fn (Document $v): Document => $v->withChildren(array_values(array_filter(
                    $v->children,
                    static fn (object $c): bool => !$c instanceof LinkReferenceDefinition,
                ))), null,
            ],
            'link definition added' => [
                "[x][] here.\n", static fn (Document $v): Document => $v->withChildren([
                    ...$v->children,
                    new LinkReferenceDefinition('/new', 'x', 'link', tooltip: 'New'),
                    new Paragraph([new Link([new Text('again')], key: 'x', namespace: 'link', refForm: RefForm::Full)]),
                ]), null,
            ],
            'abbreviation definition replaced' => [
                "HTML here.\n\n*[HTML]: Old\n", static fn (Document $v): Document => $v->withChildren([
                    new AbbreviationDef('New', 'HTML', 'abbr'),
                    ...$v->children,
                    new Paragraph([new Abbreviation('HTML', 'abbr')]),
                ]), null,
            ],
            'heading ids and their cross-references' => [
                "# A\n\nSee </#A>.\n", static fn (Document $v): Document => $v->withChildren([
                    new Heading([new Text('A')], 1),
                    ...$v->children,
                ]), new Options(headingIds: HeadingIds::KeepCase),
            ],
            'a caption number in a heading of the caption' => [
                "Text.\n",
                static fn (Document $v): Document => $v->withChildren([
                    new Paragraph(
                        [new Image(src: 'a.png', alt: 'a')],
                        caption: new Caption([new Heading([new Text('Figure '), new CaptionNumber()], 1)]),
                        attrs: new Attributes(id: 'f'),
                        role: ParagraphRole::Image,
                    ),
                    new Paragraph([new Xref('f', XrefNamespace::Heading)]),
                    ...$v->children,
                ]),
                null,
            ],
            'block image reference reversed' => ["![a][r]\n\n[r]: /i.png\n", self::reversed(...), null],
        ];
    }

    /**
     * @param string $source
     * @param \Closure(\MarkupCarve\Carve\Ast\Generated\Document): \MarkupCarve\Carve\Ast\Generated\Document $edit
     * @param \MarkupCarve\Carve\Generated\Options|null $options
     */
    #[DataProvider('changedViews')]
    public function testAChangedViewRendersOnReadonlyNodesAsTheEngineDoes(string $source, Closure $edit, ?Options $options): void
    {
        $transform = new DocumentTransform('edit', $edit);

        $result = (new ReadonlyTransforms())->of($source, [$transform], $options, null);

        self::assertNotNull($result);
        self::assertSame([], $result->diagnostics);
        $expected = Engine::renderWithDocumentTransforms($source, [$transform], $options ?? []);
        self::assertSame($expected->html, $result->html);
        self::assertEquals($expected->diagnostics, $result->diagnostics);
    }

    /**
     * Results go by node identity, so a view holding one mark twice takes the engine path.
     */
    public function testAViewHoldingANodeTwiceTakesTheEnginePath(): void
    {
        $twice = new DocumentTransform('twice', static fn (Document $v): Document => $v->withChildren([...$v->children, $v->children[0]]));

        self::assertNull((new ReadonlyTransforms())->of("A[^a].\n\n[^a]: Note.\n", [$twice], null, null));
    }

    private static function reversed(Document $view): Document
    {
        return $view->withChildren(array_reverse($view->children));
    }
}
