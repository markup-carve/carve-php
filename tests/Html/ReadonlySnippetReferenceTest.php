<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Html\Typed\ReadonlyHtml;
use MarkupCarve\Carve\Test\Support\Corpus;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-N-092, C2-N-094: a reference link in a snippet copy resolves against the file of its definition, and the copy is
 * charged its key in place of its target. The readonly render writes it as the engine path does.
 */
final class ReadonlySnippetReferenceTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function sources(): array
    {
        $files = ['part.crv' => ['text' => "{\$v}: [x][r]\n\n[r]: /child\n"]];

        return [
            // CC-2374: the definition of an included file resolves against that file.
            'definition in an included file' => ["{{ part.crv }}\n\n{{ \$v }}\n\n[r]: /parent\n", ['options' => [], 'files' => $files]],
            'definition in the document' => ["{\$v}: [x][r] and [r]\n\np {{ \$v }} q {{ \$v }}\n\n[r]: /u \"T\"\n", ['options' => []]],
            'uses past the derived-text budget' => [
                "{\$v}: [x][r]\n\n" . str_repeat('{{ $v }} ', 3000) . "\n\n[r]: /u\n",
                ['options' => []],
            ],
        ];
    }

    /**
     * A heading that holds a use takes its text and id from the copy, which a reference in a copy resolves against: the
     * engine path's.
     */
    public function testAHeadingThatHoldsAUseKeepsTheEnginePath(): void
    {
        $source = "{\$h}: New\n\n{\$v}: [go][New]\n\n= {{ \$h }}\n\n{{ \$v }}\n";

        $this->assertNull((new ReadonlyHtml())->ofSource($source, null, false));
        $this->assertStringContainsString('<a href="#New">go</a>', Carve::render($source));
    }

    /**
     * @param string $source
     * @param array<string, mixed> $case
     */
    #[DataProvider('sources')]
    public function testReferenceLinksInCopiesRenderFromReadonlyNodes(string $source, array $case): void
    {
        [$options, $host] = Opts::render(Corpus::caseOptions($case));
        $result = (new ReadonlyHtml())->ofSource($source, $options, true, $host);
        $engine = Engine::renderWithDiagnostics($source, $options ?? [], $host);

        $this->assertNotNull($result);
        $this->assertSame($engine->html, $result->html);
        $this->assertSame(
            array_map(static fn ($entry): string => (string)json_encode($entry), $engine->diagnostics),
            array_map(static fn ($entry): string => (string)json_encode($entry), $result->diagnostics),
        );
    }
}
