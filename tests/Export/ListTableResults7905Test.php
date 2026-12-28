<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Export;

use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Enum\RefForm;
use MarkupCarve\Carve\Ast\Enum\XrefNamespace;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Node\Xref;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Export\Typed\TypedParsedView;
use MarkupCarve\Carve\Extension\Bundle;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\ListTable;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The rows and the fallback of a list table take each other's results, so an export does not resolve the document again
 * (carve-php#7905).
 */
final class ListTableResults7905Test extends TestCase
{
    /**
     * @var string
     */
    private const TAIL = "\n[ref]: https://example.com \"t\"\n\n[^n]: note\n\n= H\n";

    /**
     * @return array<string, array{\MarkupCarve\Carve\Extension\Bundle}>
     */
    public static function bundles(): array
    {
        return ['with a renderer' => [ListTable::bundle()], 'without' => [ListTable::bundle()->withoutRenderers()]];
    }

    #[DataProvider('bundles')]
    public function testAnExportTakesTheResultsOfTheOtherView(Bundle $bundle): void
    {
        $cell = "[*s* ![i][ref]][ref] </#H> a[^n] b^[in </#H>]\n\n    > q\n    ^ Figure #: c\n\n    == In\n";
        $source = "> ::: list-table \"C\"\n" . (string)preg_replace('/^/m', '> ', '- - ' . $cell . "  - b\n:::") . "\n" . self::TAIL;
        $tree = Carve::parse($source, new Options(extensions: [$bundle]));

        $view = (new TypedParsedView())->of($tree);
        self::assertNotNull($view);
        self::assertNotSame($tree, $view);
        self::assertSame($view, (new TypedParsedView())->of($view));
        $core = Carve::parse($source);
        foreach (['markdown', 'plain', 'ansi'] as $target) {
            self::assertSame(Carve::writeTo($target, $core), Carve::writeTo($target, $tree), $target);
        }
    }

    #[DataProvider('bundles')]
    public function testATreeWithoutMissingResultsStaysTheSame(Bundle $bundle): void
    {
        $tree = Carve::parse("::: list-table\n- - [a](/u)\n:::\n" . self::TAIL, new Options(extensions: [$bundle]));

        self::assertSame($tree, (new TypedParsedView())->of($tree));
    }

    #[DataProvider('bundles')]
    public function testWhatNeitherViewResolvesIsResolvedAgain(Bundle $bundle): void
    {
        foreach (['[a][gone]', "x\n\n    |= [a][ref] |\n    | b |"] as $cell) {
            $tree = Carve::parse("::: list-table\n- - {$cell}\n:::\n" . self::TAIL, new Options(extensions: [$bundle]));

            self::assertNull((new TypedParsedView())->of($tree));
        }
    }

    /**
     * @return array<string, array{\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Ast\Node, string}>
     */
    public static function hostContents(): array
    {
        $xref = static fn (string $key): Xref => new Xref($key, XrefNamespace::Heading);
        $link = static fn (string $key): Link => new Link([new Text('l')], key: $key, namespace: 'link', refForm: RefForm::Full);

        return [
            'cross-references' => [$xref('H'), $xref('In'), '[H](#h)'],
            'links' => [$link('ref'), $link('two'), '[l](https://example.com "t")'],
            'abbreviations' => [new Abbreviation('A', 'abbr'), new Abbreviation('B', 'abbr'), '<abbr title="a">A</abbr>'],
        ];
    }

    #[DataProvider('hostContents')]
    public function testRowsThatDifferFromTheFallbackKeepTheirOwnResults(Node $row, Node $copy, string $expected): void
    {
        $transform = static function (Claim $claim) use ($row, $copy): BlockExtension {
            $list = $claim->typedNode()->children[0];
            $of = static function (Node $node) use ($list): Node {
                $row = $list->children[0];
                $cells = $row->children[0];
                $cell = $cells->children[0]->withChildren([new Paragraph([$node])]);

                return $list->withChildren([$row->withChildren([$cells->withChildren([$cell])])]);
            };

            $slots = new NodeSlots(['rows' => [$of($row)], 'caption' => []]);

            return new BlockExtension([], 'carve.listTable', [$of($copy)], '1', slots: $slots);
        };
        $definition = new ExtensionDefinition(
            'carve.listTable',
            '1',
            ['rows', 'caption'],
            matcher: new Matcher(BlockExtensionForm::Div, 'list-table'),
            transform: $transform,
        );
        $source = "::: list-table\n- - x\n:::\n\n[two]: /two\n\n*[A]: a\n\n*[B]: b\n\n= In\n" . self::TAIL;
        $tree = Carve::parse($source, new Options(extensions: [new Bundle([$definition])]));

        self::assertStringContainsString("| {$expected} |", Carve::writeTo('markdown', $tree));
    }
}
