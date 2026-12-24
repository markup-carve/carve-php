<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use Closure;
use LogicException;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Span;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Ast\Value\Metadata;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Extension\DocumentTransform;
use MarkupCarve\Carve\Html\Typed\ReadonlyTransforms;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Json\TypedSources;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\RenderResult;
use MarkupCarve\Carve\Test\Support\EngineOracleFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-H-215 with C2-X-054: a transform's `with...()` copy of a snippet copy keeps the copy's roundtrip carriers on the
 * readonly path, as the engine keeps the layout of the node a copy shares its position with (#7198).
 */
final class EditedSnippetCopiesTest extends TestCase
{
    /**
     * @var array<string, string>
     */
    private const FILES = ['u.crv' => "See {{ \$x }}.\n"];

    /**
     * @return array<string, array{string, string, int, string}>
     */
    public static function edits(): array
    {
        $block = "{\$x}: Hello\n\n{{ \$x }}\n";

        return [
            'ticket: metadata on the copy' => [$block, 'source', 3, 'meta'],
            'metadata on the copy, parsed' => [$block, 'parsed', 3, 'meta'],
            'metadata on the copy, decoded' => [$block, 'decoded', 3, 'meta'],
            'lang on the copy' => [$block, 'source', 3, 'lang'],
            'text inside the copy' => [$block, 'source', 4, 'value'],
            'second copy' => ["{\$x}: Hello\n\n{{ \$x }}\n\n{{ \$x }}\n", 'source', 5, 'meta'],
            'copy in a list item' => ["{\$x}: Hello\n\n- {{ \$x }}\n- {{ \$x }}\n", 'source', 8, 'lang'],
            'copy in a quote' => ["{\$x}: Hello\n\n> {{ \$x }}\n", 'source', 4, 'meta'],
            'copy with attributes' => ["{\$x .c}: Hello\n\n{{ \$x }}\n", 'source', 3, 'lang'],
            'inline span edited' => ["{\$x}: Hello\n\nSay {{ \$x }} and {{ \$x }}.\n", 'source', 5, 'lang'],
            'include holding a use, edited' => ["{\$x}: Hello\n\n{{ u.crv }}\n", 'source', 3, 'children'],
            'include holding a use, content edited' => ["{\$x}: Hello\n\n{{ u.crv }}\n", 'source', 4, 'lang'],
        ];
    }

    #[DataProvider('edits')]
    public function testReadonlyRenderKeepsTheCarriersOfAnEditedCopy(string $source, string $form, int $at, string $edit): void
    {
        $input = $this->input($source, $form);
        $transforms = [self::edit($at, $edit)];
        $readonly = (new ReadonlyTransforms())->of($input, $transforms, self::options(), null);
        self::assertNotNull($readonly, 'takes the readonly path');
        $engine = EngineOracleFixture::load('EditedSnippetCopiesTest/renders')[$this->dataName()];
        self::assertSame($engine, self::shape($readonly));
    }

    #[DataProvider('edits')]
    public function testTheEngineGivesTheStoredRender(string $source, string $form, int $at, string $edit): void
    {
        $input = TypedSources::input($this->input($source, $form));
        $result = Engine::renderWithDocumentTransforms($input, [self::edit($at, $edit)], self::options());
        self::assertSame(EngineOracleFixture::load('EditedSnippetCopiesTest/renders')[$this->dataName()], self::shape($result));
    }

    public function testEngineGivesTheCopyOfAParsedTreeItsPosition(): void
    {
        $doc = Carve::parse("{\$x}: Hello\n\n{{ \$x }}\n");
        $result = Engine::renderWithDocumentTransforms(TypedSources::input($doc), [self::edit(3, 'meta')], self::options());

        self::assertStringContainsString('<p data-carve-snippet="1:block:$x">Hello</p>', $result->html);
    }

    private function input(string $source, string $form): Document|string
    {
        $parseOptions = new Options(includes: self::options()->includes);

        return match ($form) {
            'source' => $source,
            'parsed' => Carve::parse($source, $parseOptions),
            default => Carve::decodeTree(Carve::encodeTree(Carve::parse($source, $parseOptions))),
        };
    }

    private static function options(): Options
    {
        $files = static fn (IncludeRequest $request): IncludeResponse => new IncludeResponse(self::FILES[$request->path], $request->path);

        return new Options(roundtrip: true, includes: new Includes($files));
    }

    /**
     * Replaces the node at pre-order position `$at` of the child lists with its edit.
     */
    private static function edit(int $at, string $edit): DocumentTransform
    {
        $change = match ($edit) {
            'meta' => static fn (Node $node): Node => $node instanceof Paragraph
                ? $node->withMetadata(new Metadata(title: [new Text('T')]))
                : throw new LogicException('not a paragraph'),
            'lang' => static fn (Node $node): Node => $node instanceof Paragraph || $node instanceof Span
                ? $node->withLang('de')
                : throw new LogicException('not a paragraph or span'),
            'value' => static fn (Node $node): Node => $node instanceof Text
                ? $node->withValue($node->value . '!')
                : throw new LogicException('not a text'),
            default => static fn (Node $node): Node => self::withChildren($node, (new NodeWalker($node))->children($node)),
        };

        return new DocumentTransform('edit', static function (Document $view) use ($at, $change): Document {
            $count = 0;
            $doc = self::replace($view, $count, $at, $change);
            self::assertInstanceOf(Document::class, $doc);

            return $doc;
        });
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param int $count
     * @param int $at
     * @param \Closure(\MarkupCarve\Carve\Ast\Node): \MarkupCarve\Carve\Ast\Node $change
     */
    private static function replace(Node $node, int &$count, int $at, Closure $change): Node
    {
        if ($count++ === $at) {
            return $change($node);
        }
        $children = (new NodeWalker($node))->children($node);
        $kept = [];
        foreach ($children as $child) {
            $kept[] = self::replace($child, $count, $at, $change);
        }

        return $kept === $children ? $node : self::withChildren($node, $kept);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param array<\MarkupCarve\Carve\Ast\Node> $children
     *
     * @throws \LogicException
     */
    private static function withChildren(Node $node, array $children): Node
    {
        return match (true) {
            $node instanceof Document, $node instanceof ListNode, $node instanceof ListItem, $node instanceof BlockQuote,
            $node instanceof IncludeNode, $node instanceof Paragraph, $node instanceof Span => $node->withChildren($children),
            default => throw new LogicException('no child list to keep'),
        };
    }

    /**
     * @return array{string, array<array{string, string|null}>}
     */
    private static function shape(RenderResult $result): array
    {
        return [$result->html, array_map(static fn (Diagnostic $d): array => [$d->code->value, $d->path], $result->diagnostics)];
    }
}
