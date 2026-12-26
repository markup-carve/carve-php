<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Include;

use MarkupCarve\Carve\Cli\Command;
use MarkupCarve\Carve\Engine;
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
        // The mutable tree takes the engine renderer, which reads the same rule.
        self::assertSame($html, self::render("L[^n]\n\n[^n]: {{ a }}\n", $files, ['headingShift' => 1, 'sourceLines' => false]));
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
     * @param string $source
     * @param array<string, string> $files
     * @param array<string, mixed> $options
     */
    private static function render(string $source, array $files, array $options = []): string
    {
        $resolver = static fn (array $request): array => isset($files[$request['path']])
            ? ['text' => $files[$request['path']], 'id' => $request['path']] : ['error' => 'not-found'];

        return (string)preg_replace('/^ +/m', '', Engine::render($source, $options + ['includes' => ['resolver' => $resolver]]));
    }
}
