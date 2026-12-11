<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\AstVersion;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\ProseMirror\ProseMirrorRenderer;
use MarkupCarve\Carve\ProseMirror\ProseMirrorToCarve;
use MarkupCarve\Carve\Writer\CompareSession;
use MarkupCarve\Carve\Writer\PlainReadbackProof;
use MarkupCarve\Carve\Writer\TextWriteContext;
use PHPUnit\Framework\TestCase;

/**
 * @phpstan-type EditorNode array{
 *     type: string, text?: string, attrs?: array<string, int|string>,
 *     content?: list<EditorNode>, marks?: list<EditorNode>
 * }
 */
final class PlainReadbackProofTest extends TestCase
{
    public function testEveryCertifiedVariantReadsBackAsItsTree(): void
    {
        $proof = new PlainReadbackProof();
        $compare = new CompareSession(new TextWriteContext());
        $certified = 0;
        for ($variant = 0; $variant < 1000; $variant++) {
            $bridge = new ProseMirrorToCarve();
            $input = self::document($variant);
            $tree = $bridge->toTree($input);
            $source = $bridge->convert($input);
            if (!$proof->proves($tree, $source)) {
                continue;
            }
            $certified++;
            $read = Carve::parse($source);
            $wanted = new Document($tree->children, AstVersion::CURRENT);
            $actual = new Document($read->children, AstVersion::CURRENT);
            self::assertSame($compare->fingerprint($wanted), $compare->fingerprint($actual), (string)$variant);
        }

        self::assertSame(1000, $certified);
    }

    public function testSpecialSyntaxStaysOnTheFullReadbackPath(): void
    {
        $bridge = new ProseMirrorToCarve();
        $input = ['type' => 'doc', 'content' => [self::paragraph(0, 'a*b')]];
        $tree = $bridge->toTree($input);

        self::assertFalse((new PlainReadbackProof())->proves($tree, $bridge->convert($input)));
    }

    public function testEditorTablesAndNestedListsWithCodeReadBack(): void
    {
        $proof = new PlainReadbackProof();
        $compare = new CompareSession(new TextWriteContext());
        $renderer = new ProseMirrorRenderer();
        $bridge = new ProseMirrorToCarve();
        for ($variant = 0; $variant < 1000; $variant++) {
            if ($variant % 2 === 0) {
                $columns = 2 + $variant % 3;
                $source = '|= ' . implode(' |= ', array_map(
                    static fn (int $at): string => 'H' . $at,
                    range(0, $columns - 1),
                )) . " |\n";
                for ($row = 0; $row < 1 + $variant % 4; $row++) {
                    $cells = [];
                    for ($column = 0; $column < $columns; $column++) {
                        $cells[] = match ($column % 3) {
                            0 => 'r' . $row,
                            1 => '*v' . $variant . '*',
                            default => '`c' . $column . '`',
                        };
                    }
                    $source .= '| ' . implode(' | ', $cells) . " |\n";
                }
            } else {
                $source = "- item A *bold* `code`\n";
                for ($depth = 1; $depth <= 1 + $variant % 3; $depth++) {
                    $source .= str_repeat('  ', $depth) . "- nested $depth\n";
                }
                $source .= "- item B\n";
            }
            $input = $renderer->renderJson(Carve::parse($source));
            $tree = $bridge->toTree($input);
            $written = $bridge->convert($input);
            self::assertTrue($proof->proves($tree, $written), (string)$variant);
            $read = Carve::parse($written);
            self::assertSame($compare->fingerprint($tree), $compare->fingerprint($read), (string)$variant);
        }
    }

    /**
     * @return EditorNode
     */
    private static function document(int $variant): array
    {
        $blocks = [];
        for ($index = 0; $index < 1 + $variant % 4; $index++) {
            $shape = ($variant + $index) % 4;
            if ($shape === 0) {
                $blocks[] = self::paragraph($variant);
            } elseif ($shape === 1) {
                $blocks[] = [
                    'type' => 'heading',
                    'attrs' => ['level' => 1 + $variant % 4],
                    'content' => [self::text('Section ' . ($variant + $index))],
                ];
            } elseif ($shape === 2) {
                $items = [];
                for ($item = 0; $item < 1 + $variant % 3; $item++) {
                    $items[] = ['type' => 'listItem', 'content' => [self::paragraph($variant + $item)]];
                }
                $blocks[] = ['type' => 'bulletList', 'content' => $items];
            } else {
                $blocks[] = self::table($variant);
            }
        }

        return ['type' => 'doc', 'content' => $blocks];
    }

    /**
     * @return EditorNode
     */
    private static function table(int $variant): array
    {
        $head = [];
        $body = [];
        for ($column = 0; $column < 1 + $variant % 3; $column++) {
            $head[] = ['type' => 'tableHeader', 'content' => [self::paragraph($variant + $column)]];
            $body[] = ['type' => 'tableCell', 'content' => [self::paragraph($variant + $column)]];
        }

        return [

            'type' => 'table',
            'content' => [
                ['type' => 'tableRow', 'content' => $head],
                ['type' => 'tableRow', 'content' => $body],
            ],
        ];
    }

    /**
     * @return EditorNode
     */
    private static function paragraph(int $variant, ?string $override = null): array
    {
        return [

            'type' => 'paragraph',
            'content' => $override !== null ? [self::text($override)] : [
                self::text('Word ' . $variant . ', '),
                self::text('bold', [['type' => 'bold']]),
                self::text(' and '),
                self::text('link', [
                    ['type' => 'italic'],
                    ['type' => 'link', 'attrs' => ['href' => 'https://example.com/' . ($variant % 19) . ($variant % 7 === 0 ? '/' : '')]],
                ]),
            ],
        ];
    }

    /**
     * @param string $value
     * @param list<EditorNode> $marks
     *
     * @return EditorNode
     */
    private static function text(string $value, array $marks = []): array
    {
        return ['type' => 'text', 'text' => $value] + ($marks === [] ? [] : ['marks' => $marks]);
    }
}
