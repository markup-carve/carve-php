<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Snippet;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\DocumentTransform;
use MarkupCarve\Carve\Extension\EngineViewTransform;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

/**
 * C2-A-173, C2-N-093: render findings of a snippet-expanded render point into the authored tree (carve#7791).
 */
final class SnippetFindingPathsTest extends TestCase
{
    /**
     * @param string $source
     * @param array<string, mixed> $options
     *
     * @return array<array{0: string, 1: string|null, 2: string|null}>
     */
    private static function located(string $source, array $options = []): array
    {
        $out = [];
        foreach (Carve::renderWithDiagnostics($source, ...Opts::render($options))->diagnostics as $entry) {
            $at = $entry->range;
            $range = $at === null ? null : substr($source, $at->startOffset, $at->endOffset - $at->startOffset);
            $out[] = [$entry->code->value, $entry->path, $range];
        }

        return $out;
    }

    public function testFindingOnCopiedNodeIsPlacedAtTheDefinitionNode(): void
    {
        self::assertSame(
            [['carrier-attribute-dropped', '/children/0/children/0', 'data-carve-raw=l']],
            self::located("{\$v}{c}: []{data-carve-raw=l}\n{{ \$v }}"),
        );
        self::assertSame(
            [['destination-denied', '/children/0/children/0/href', 'javascript:a']],
            self::located("{\$v}: [x](javascript:a)\n\n> a {{ \$v }}"),
        );
    }

    public function testFindingInNestedCopyIsPlacedAtTheInnermostDefinition(): void
    {
        self::assertSame(
            [['destination-denied', '/children/0/children/0/href', 'javascript:a']],
            self::located("{\$w}: [x](javascript:a)\n{\$v}: b {{ \$w }}\n\na {{ \$v }}"),
        );
    }

    public function testAuthoredNodeAfterACopyOfSeveralNodesKeepsItsIndex(): void
    {
        self::assertSame(
            [['destination-denied', '/children/1/children/3/href', 'javascript:c']],
            self::located("{\$v}: *a* `b` c\n\nx {{ \$v }} [y](javascript:c)"),
        );
        self::assertSame(
            [['snippet-unresolved', '/children/3', '{{ $missing }}']],
            self::located("{\$v}: *a* `b` c\n\n{{ \$v }}\n\n{{ \$v }}\n\n{{ \$missing }}"),
        );
    }

    public function testRefusedUseOfASuppliedTreeIsPlacedAtTheUse(): void
    {
        $tree = Carve::decodeTree((string)json_encode([
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [
                [

                    'type' => 'paragraph',
                    'children' => [
                        ['type' => 'text', 'value' => 'a'],
                        ['type' => 'snippet_use', 'name' => 'missing', 'mode' => 'inline'],
                    ],
                ],
            ],
        ]));
        $diagnostics = Carve::renderWithDiagnostics($tree)->diagnostics;
        self::assertSame('snippet-unresolved', $diagnostics[0]->code->value);
        self::assertSame('/children/0/children/1', $diagnostics[0]->path);
    }

    public function testFindingInIncludedDefinitionIsRangedInThatFile(): void
    {
        $files = ['c.crv' => "{\$v}: [x](javascript:a)\n\n[d](javascript:a)\n"];
        $includes = [
            'resolver' => static fn (array $request): array => isset($files[$request['path']])
                ? ['text' => $files[$request['path']], 'id' => $request['path']]
                : ['error' => 'not-found'],
        ];
        $source = "hello javascript:a\n\n{{ c.crv }}\n\n{{ \$v }} javascript:a\n";
        $diagnostics = Carve::renderWithDiagnostics($source, ...Opts::render(['includes' => $includes]))->diagnostics;
        $found = array_map(
            static fn ($entry): array => [$entry->path, $entry->file, $entry->range?->startOffset, $entry->range?->endOffset],
            $diagnostics,
        );
        self::assertSame([
            ['/children/1/children/1/children/0/href', 'c.crv', 29, 41],
            ['/children/1/children/0/children/0/href', 'c.crv', 10, 22],
        ], $found);
    }

    public function testFindingInACopyKeepsItsPathThroughAChangedTransformView(): void
    {
        $append = new DocumentTransform('append', new EngineViewTransform(static function (Node $view): Node {
            $text = new Node('text');
            $text->f['value'] = 'z';
            $view->children[] = new Node('paragraph', [$text]);

            return $view;
        }));
        $source = "{\$v}: [x](javascript:a)\n\nb {{ \$v }} [y](javascript:b)\n";
        $paths = array_map(
            static fn ($entry): ?string => $entry->path,
            Carve::renderWithDocumentTransforms($source, [$append])->diagnostics,
        );
        self::assertSame(['/children/0/children/0/href', '/children/1/children/3/href'], $paths);
    }

    public function testFindingAfterACopyKeepsItsIndexWhenATransformReturnsANewRoot(): void
    {
        $rebuild = new DocumentTransform('rebuild', new EngineViewTransform(static function (Node $view): Node {
            $root = new Node('document', $view->children);
            $root->f = $view->f;

            return $root;
        }));
        $source = "{\$v}: *a* `b` c\n\nx {{ \$v }} [y](javascript:c)\n";
        $paths = array_map(
            static fn ($entry): ?string => $entry->path,
            Carve::renderWithDocumentTransforms($source, [$rebuild])->diagnostics,
        );
        self::assertSame(['/children/1/children/3/href'], $paths);
    }

    public function testEveryRenderFindingPathResolvesInTheParsedTree(): void
    {
        $sources = [
            "{\$v}: *a* [x](javascript:a) c\n\n- x {{ \$v }} {{ \$v }} [y](javascript:b) {{ \$u }}\n- {{ \$v }}{data-carve-raw=q}\n",
            "{\$v}{data-carve-raw=k}: a []{data-carve-raw=l}\n\n{{ \$v }}\n\n> {{ \$v }} b []{data-carve-raw=m}\n",
            "{\$w}: {{ \$w }} []{data-carve-raw=l}\n{\$v}: {{ \$w }} {{ \$w }}\n\n| {{ \$v }} | [y](javascript:b) |\n",
        ];
        foreach ($sources as $source) {
            $tree = json_decode(Carve::encodeTree(Carve::parse($source)), true, 512, JSON_THROW_ON_ERROR);
            $diagnostics = Carve::renderWithDiagnostics($source)->diagnostics;
            self::assertNotSame([], $diagnostics, $source);
            foreach ($diagnostics as $entry) {
                $node = $tree;
                foreach (array_slice(explode('/', (string)$entry->path), 1) as $step) {
                    $node = is_array($node) ? ($node[$step] ?? null) : null;
                }
                self::assertNotNull($node, $source . ' ' . $entry->code->value . ' ' . $entry->path);
            }
        }
    }
}
