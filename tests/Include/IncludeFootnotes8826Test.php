<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Include;

use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Cli\Command;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Include\IncludeFailure;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#8826: a file that a footnote includes. Its blocks stand in the place of the include (C2-N-075, C2-H-091), its
 * own notes are read when their number comes up (C2-H-087), and the include report lists every directive (C2-N-083).
 */
final class IncludeFootnotes8826Test extends TestCase
{
    /**
     * @var string
     */
    private const BACK = '<a href="#fnref1" role="doc-backlink" aria-label="Back to reference">↩</a>';

    /**
     * @return array<string, array{array<string, string>, string}>
     */
    public static function endings(): array
    {
        return [
            'a paragraph' => [['a' => "Note text.\n"], '<p>Note text.' . self::BACK . '</p>'],
            'the last of two paragraphs' => [['a' => "One.\n\nTwo.\n"], "<p>One.</p>\n<p>Two." . self::BACK . '</p>'],
            'an include in the include' => [['a' => "{{ b }}\n", 'b' => "B.\n"], '<p>B.' . self::BACK . '</p>'],
            'definitions and a comment behind it' => [['a' => "P.\n\n%% c\n\n[x]: /u\n"], '<p>P.' . self::BACK . '</p>'],
            'a list' => [['a' => "- x\n"], "<ul>\n<li>x</li>\n</ul>\n<p>" . self::BACK . '</p>'],
            'an empty file' => [['a' => ''], '<p>' . self::BACK . '</p>'],
            'a missing file' => [[], '<p>{{ a }}' . self::BACK . '</p>'],
            'a missing file in the include' => [['a' => "{{ b }}\n"], '<p>{{ b }}' . self::BACK . '</p>'],
        ];
    }

    /**
     * @param array<string, string> $files
     * @param string $note
     */
    #[DataProvider('endings')]
    public function testBacklinkJoinsTheLastIncludedParagraph(array $files, string $note): void
    {
        $html = self::render("L[^n]\n\n[^n]: {{ a }}\n", $files);

        self::assertStringContainsString("<li id=\"fn1\">\n" . $note . "\n</li>", $html);
    }

    public function testNotesOfNestedIncludesAreCountedOnce(): void
    {
        $html = self::render("L[^n]\n\n[^n]: {{ a }}\n", [
            'a' => "A[^l]\n\n[^l]: {{ b }}\n",
            'b' => "B[^z]\n\n[^z]: inner\n",
        ]);

        self::assertStringContainsString('<p>B<a id="fnref3" href="#fn3"', $html);
        self::assertStringContainsString('<p>inner<a href="#fnref3" role="doc-backlink" aria-label="Back to reference">↩</a></p>', $html);
        self::assertStringNotContainsString('fnref3-2', $html);
    }

    /**
     * C2-H-150, C2-H-023: a definition is read as a note where its number comes up, and not at all when unused.
     */
    public function testHeadingsAndCaptionsOfAnIncludedDefinitionAreReadWithItsNote(): void
    {
        $figure = "![i](u.png)\n%s^ Figure #: %s\n\n";
        $files = [

            'a' => "[^u]: ## H\n\n    " . sprintf($figure, '    ', 'u') . "[^l]: ## H\n\n    " . sprintf($figure, '    ', 'l')
            . "A[^l]\n\n## H\n\n" . sprintf($figure, '', 'a'),
        ];
        foreach (["{{ a }}\n", "L[^n]\n\n[^n]: {{ a }}\n"] as $source) {
            $html = self::render($source, $files);

            self::assertStringContainsString('Figure 1: a', $html);
            self::assertStringContainsString('Figure 2: l', $html);
            self::assertSame(1, substr_count($html, 'id="H"'));
            self::assertStringContainsString('<h2 id="H-2">', $html);
            self::assertStringNotContainsString('H-3', $html);
        }
    }

    /**
     * C2-H-087: the tree numbers the notes as the HTML does.
     */
    public function testTheTreeNumbersNoNoteOfAnUnusedDefinition(): void
    {
        $files = ['a' => "[^u]: unused[^q]\n\n[^q]: Q\n\nA[^l]\n\n[^l]: LL\n"];
        $tree = Carve::parse("L[^n] ^[z]\n\n[^n]: {{ a }}\n", self::options($files));
        $numbers = [];
        foreach ((new NodeWalker($tree))->walk() as $node) {
            if ($node instanceof FootnoteRef) {
                $numbers[$node->key] = $node->number;
            }
        }

        self::assertSame(['n' => 1, 'q' => null, 'l' => 3], $numbers);
    }

    public function testIncludeReportListsRefusedDirectives(): void
    {
        $dir = sys_get_temp_dir() . '/carve-8826-' . uniqid('', true);
        mkdir($dir);
        file_put_contents($dir . '/a.crv', "{{ t.csv @code:csv @rows:1-1 }}\n");
        file_put_contents($dir . '/main.crv', "{{ a.crv }}\n\n{{ a.crv @bad }}\n");
        $dependencies = [
            ['path' => 'a.crv', 'file' => 'a.crv', 'read' => true],
            ['path' => 't.csv', 'from' => 'a.crv', 'read' => false],
            ['path' => 'a.crv', 'read' => false],
        ];

        foreach ([['render'], ['render', '--to', 'plain'], ['diagnostics'], ['ast'], ['ast', '--view', 'render']] as $command) {
            self::assertSame($dependencies, self::report([...$command, $dir . '/main.crv']), implode(' ', $command));
        }
        self::assertSame(
            [['path' => 'a.crv', 'read' => false], ['path' => 'a.crv', 'read' => false]],
            self::report(['render', '--no-includes', $dir . '/main.crv']),
        );
    }

    /**
     * @param list<string> $args
     *
     * @return mixed
     */
    private static function report(array $args): mixed
    {
        $in = fopen('php://memory', 'r+');
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        self::assertIsResource($in);
        self::assertIsResource($out);
        self::assertIsResource($err);
        $path = tempnam(sys_get_temp_dir(), 'carve-8826-');
        self::assertIsString($path);
        Command::main([$args[0], '--report-includes', $path, ...array_slice($args, 1)], $in, $out, $err);
        $report = json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        return $report['files'][0]['dependencies'] ?? null;
    }

    /**
     * The HTML without its indent, from the typed renderer and from the engine renderer, which read one rule.
     *
     * @param string $source
     * @param array<string, string> $files
     */
    private static function render(string $source, array $files): string
    {
        $resolver = static fn (array $request): array => isset($files[$request['path']])
            ? ['text' => $files[$request['path']], 'id' => $request['path']] : ['error' => 'not-found'];
        $html = Engine::render($source, ['includes' => ['resolver' => $resolver]]);
        self::assertSame($html, Carve::render($source, self::options($files)));

        return (string)preg_replace('/^ +/m', '', $html);
    }

    /**
     * @param array<string, string> $files
     */
    private static function options(array $files): Options
    {
        return new Options(includes: new Includes(
            static fn (IncludeRequest $request): IncludeResponse => isset($files[$request->path])
                ? new IncludeResponse($files[$request->path], $request->path)
                : new IncludeResponse(failure: IncludeFailure::NotFound),
        ));
    }
}
