<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use Closure;
use MarkupCarve\Carve\Ast\Generated\BlockExtension;
use MarkupCarve\Carve\Ast\Generated\Div;
use MarkupCarve\Carve\Ast\Generated\FootnoteRef;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\Image;
use MarkupCarve\Carve\Ast\Generated\Link;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ClaimForm;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Generated\Options;
use MarkupCarve\Carve\Json\TypedTree;
use MarkupCarve\Carve\Writer\ReadbackParse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#7028: a source claim transform gets the claimed node before reference resolution on every parse path
 * (C2-X-005, C2-X-009, C2-A-106); the tree resolves the extension's fallback after the claims (C2-X-032).
 */
final class ClaimBeforeResolutionTest extends TestCase
{
    /**
     * @var list<list<string|int|null>>
     */
    private array $seen = [];

    public function testTheTransformSeesReferenceLinksUnresolvedOnEveryPath(): void
    {
        $source = "[k]: /url\n\n::: item\n[k][] and [x](/y)\n:::\n";
        $seen = [];
        foreach ($this->paths() as $name => $run) {
            $run($source, $this->definition($this->hrefs(...)));
            $seen[$name] = $this->taken();
        }

        self::assertSame(['engine' => [[null, '/y']], 'parse' => [[null, '/y']], 'render' => [[null, '/y']]], $seen);
        $html = Carve::render($source, new Options(extensions: [$this->definition($this->hrefs(...))]));
        self::assertStringContainsString('<a href="/url">k</a>', $html);
    }

    /**
     * @return array<string, array{string, \Closure(\MarkupCarve\Carve\Ast\Node): (string|int|null)}>
     */
    public static function resolvedFields(): array
    {
        $href = static fn (Node $node): ?string => $node instanceof Link ? $node->href ?? '-' : null;
        $src = static fn (Node $node): ?string => $node instanceof Image ? $node->src ?? '-' : null;
        $id = static fn (Node $node): ?string => $node instanceof Heading ? $node->generatedId ?? '-' : null;
        $number = static fn (Node $node): ?int => $node instanceof FootnoteRef ? $node->number ?? -1 : null;

        return [
            'reference link defined later' => ["::: item\nA [link][foo].\n:::\n\n[foo]: /later \"T\"\n", $href],
            'reference image' => ["[i]: /i.png\n\n::: item\n![alt][i]\n:::\n", $src],
            'heading id' => ["# Head\n\n::: item\n# Head\n:::\n", $id],
            'footnote number' => ["::: item\nNote[^n].\n:::\n\n[^n]: foot\n", $number],
            'in a quote' => ["[k]: /url\n\n> ::: item\n> [k] here\n> :::\n", $href],
        ];
    }

    /**
     * @param string $source
     * @param \Closure(\MarkupCarve\Carve\Ast\Node): (string|int|null) $field
     */
    #[DataProvider('resolvedFields')]
    public function testEveryResolvedFieldIsClearedAsTheEngineClearsIt(string $source, Closure $field): void
    {
        $record = function (Div $div) use ($field): array {
            $out = [];
            foreach ((new NodeWalker($div))->walk() as $node) {
                $value = $field($node);
                if ($value !== null) {
                    $out[] = $value;
                }
            }

            return $out;
        };
        $seen = [];
        foreach ($this->paths() as $name => $run) {
            $run($source, $this->definition($record));
            $seen[$name] = $this->taken();
        }

        self::assertNotSame([], $seen['engine'][0]);
        self::assertSame($seen['engine'], $seen['parse']);
        self::assertSame($seen['engine'], $seen['render']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function keptShapes(): array
    {
        return [
            'reference link' => ["[k]: /url\n\n::: item\n[k][] and [x](/y)\n:::\n"],
            'heading and note' => ["::: item\n# Head\n\nNote[^n].\n:::\n\n[^n]: foot\n"],
            'nested claim below a kept copy' => ["[k]: /url\n\n::: item\nx\n\n::: item\n[k][]\n:::\n:::\n"],
        ];
    }

    #[DataProvider('keptShapes')]
    public function testATransformKeepingTheClaimedNodesGivesTheEngineTree(string $source): void
    {
        $keep = static fn (Div $div): BlockExtension => new BlockExtension(
            children: $div->children,
            name: 'm.item',
            version: '1',
            fallback: $div->children,
        );
        $this->assertEngineTree($source, $keep);
    }

    public function testALinkTheTransformRebuildsFromTheViewIsResolvedAsTheEngineResolvesIt(): void
    {
        $source = "[k]: /url\n\n::: item\n[k][]\n:::\n";
        $rebuild = static function (Div $div): BlockExtension {
            $paragraph = $div->children[0];
            self::assertInstanceOf(Paragraph::class, $paragraph);
            $link = $paragraph->children[0];
            self::assertInstanceOf(Link::class, $link);
            $fallback = [new Paragraph([$link->withChildren([new Text('new')])])];

            return new BlockExtension(children: [], name: 'm.item', version: '1', fallback: $fallback);
        };

        // C2-A-138: the engine leaks the position of the link the transform rebuilt into an unpositioned tree.
        $tree = $this->assertEngineTree($source, $rebuild, withoutPositions: true);
        self::assertStringContainsString('"href":"/url"', $tree);
        self::assertStringNotContainsString('"pos"', $tree);
    }

    public function testAnUnpositionedParseHandsTheTransformThePositionsTheEngineHandsIt(): void
    {
        $source = "Intro.\n\n::: item\nx *y*\n:::\n\n> ::: item\n> [k]\n> :::\n\n[k]: /url\n";
        $positions = static function (Div $div): array {
            $out = [];
            foreach ((new NodeWalker($div))->walk() as $node) {
                $pos = $node->pos ?? null;
                $out[] = $pos === null ? '-' : $pos->startOffset . '-' . $pos->endOffset;
            }

            return $out;
        };
        $definition = $this->definition($positions);

        $engine = Carve::encodeTree(TypedTree::fromInternal(Engine::parse($source, ['extensions' => [$definition]], false), null));
        $engineSeen = $this->taken();
        $typed = Carve::encodeTree(Carve::parse($source, new Options(extensions: [$definition]), false));

        self::assertSame($engineSeen, $this->taken());
        self::assertNotContains('-', array_merge(...$engineSeen));
        self::assertSame($engine, $typed);
        self::assertStringNotContainsString('"pos"', $typed);
    }

    public function testTheWriterReadBackOfAClaimedSourceIsTheEngineTree(): void
    {
        $source = "[k]: /url\n\n::: item\n[k][] and [x](/y)\n:::\n\n> ::: item\n> [k]\n> :::\n";
        $definition = $this->definition($this->hrefs(...));

        $engine = TypedTree::fromInternal(Engine::parse($source, ['extensions' => [$definition]], false), null);
        $engineSeen = $this->taken();
        $readBack = (new ReadbackParse([$definition]))->tree($source);

        self::assertSame($engineSeen, $this->taken());
        self::assertSame([[null, '/y'], [null]], $engineSeen);
        self::assertSame(Carve::encodeTree($engine), Carve::encodeTree($readBack));
    }

    /**
     * @param string $source
     * @param \Closure(\MarkupCarve\Carve\Ast\Generated\Div): \MarkupCarve\Carve\Ast\Generated\BlockExtension $transform
     * @param bool $withoutPositions Compare with the engine tree without the positions it leaks into an unpositioned tree.
     */
    private function assertEngineTree(string $source, Closure $transform, bool $withoutPositions = false): string
    {
        $definition = new ExtensionDefinition(
            'm.item',
            '1',
            matcher: new Matcher(ClaimForm::Div, 'item'),
            transform: static function (Claim $claim) use ($transform): BlockExtension {
                $div = $claim->typedNode();
                self::assertInstanceOf(Div::class, $div);

                return $transform($div);
            },
        );
        $engine = Carve::encodeTree(TypedTree::fromInternal(Engine::parse($source, ['extensions' => [$definition]], false), null));
        if ($withoutPositions) {
            $engine = (string)preg_replace('/"pos":\{[^}]*\},/', '', $engine);
        }
        $typed = Carve::encodeTree(Carve::parse($source, new Options(extensions: [$definition]), false));

        self::assertSame($engine, $typed);

        return $typed;
    }

    /**
     * @return array<string, \Closure(string, \MarkupCarve\Carve\Extension\ExtensionDefinition): void>
     */
    private function paths(): array
    {
        return [
            'engine' => static function (string $source, ExtensionDefinition $definition): void {
                Engine::parse($source, ['extensions' => [$definition]]);
            },
            'parse' => static function (string $source, ExtensionDefinition $definition): void {
                Carve::parse($source, new Options(extensions: [$definition]));
            },
            'render' => static function (string $source, ExtensionDefinition $definition): void {
                Carve::render($source, new Options(extensions: [$definition]));
            },
        ];
    }

    /**
     * @return list<string|null>
     */
    private function hrefs(Div $div): array
    {
        $out = [];
        foreach ((new NodeWalker($div))->filter(Link::class) as $link) {
            assert($link instanceof Link);
            $out[] = $link->href;
        }

        return $out;
    }

    /**
     * @param \Closure(\MarkupCarve\Carve\Ast\Generated\Div): list<string|int|null> $record
     */
    private function definition(Closure $record): ExtensionDefinition
    {
        return new ExtensionDefinition(
            'm.item',
            '1',
            matcher: new Matcher(ClaimForm::Div, 'item'),
            transform: function (Claim $claim) use ($record): BlockExtension {
                $div = $claim->typedNode();
                self::assertInstanceOf(Div::class, $div);
                $this->seen[] = $record($div);

                return new BlockExtension(
                    children: [new Paragraph([new Text('b')])],
                    name: 'm.item',
                    version: '1',
                    fallback: $div->children,
                );
            },
        );
    }

    /**
     * @return list<list<string|int|null>>
     */
    private function taken(): array
    {
        $seen = $this->seen;
        $this->seen = [];

        return $seen;
    }
}
