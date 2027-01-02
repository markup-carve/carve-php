<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use MarkupCarve\Carve\Cli\Command;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#7646 (C2-H-137, C2-T-005): every command reads the options `--option` names or refuses them.
 */
final class NamedOption7646Test extends TestCase
{
    /**
     * @var string
     */
    private const TABLE = "| aaa | b |\n| c | d |\n";

    /**
     * @return array<string, array{array<string>, string, string}>
     */
    public static function refusedOptions(): array
    {
        $cases = [];
        $tree = self::callCli(['ast'], self::TABLE)[1];
        foreach (
            [
                ['ast'], ['diagnostics'], ['fix'], ['flatten'], ['fmt'], ['fmt', '--from-ast'], ['lint'], ['migrate-ast'],
                ['render'], ['render', '--from-ast'], ['render', '--to', 'plain'],
            ] as $command
        ) {
            $input = $command === ['migrate-ast'] || in_array('--from-ast', $command, true) ? $tree : "a\n";
            $name = implode(' ', $command);
            $cases[$name . ' nope'] = [[...$command, '--option', 'nope=1'], $input, 'option nope: unknown option'];
            $cases[$name . ' maxDepth'] = [[...$command, '--option', 'maxDepth=1'], $input, 'option maxDepth: not read by this call'];
        }
        $cases['lint sections'] = [['lint', '--option', 'sections=false'], "a\n", 'option sections: not read by this call'];
        $cases['lint bad rule'] = [['lint', '--option', 'rules={"nope":"on"}'], "a\n", 'option rules: invalid rule nope'];
        $cases['migrate-ast extensions'] = [
            ['migrate-ast', '--option', 'extensions=[]'], $tree, 'option extensions: not read by this call',
        ];
        $cases['render to plain rules'] = [
            ['render', '--to', 'plain', '--option', 'rules={}'], "a\n", 'option rules: not read by this call',
        ];
        $cases['render to plain softBreak'] = [
            ['render', '--to', 'plain', '--option', 'softBreak="br"'], "a\nb\n", 'option softBreak: not read by the plain export',
        ];
        $cases['render a tree to plain headingIds'] = [
            ['render', '--from-ast', '--to', 'plain', '--option', 'headingIds="lower"'], $tree,
            'option headingIds: not read by the plain export',
        ];
        $cases['render to markdown sections'] = [
            ['render', '--to', 'markdown', '--option', 'sections=true'], "a\n", 'option sections: not read by the markdown export',
        ];
        $cases['fmt from-ast normalize'] = [
            ['fmt', '--from-ast', '--option', 'normalize=true'], $tree, 'conflicting fmt flags',
        ];

        return $cases;
    }

    /**
     * @param array<string> $args
     * @param string $input
     * @param string $message
     */
    #[DataProvider('refusedOptions')]
    public function testAnOptionTheCommandDoesNotReadIsRefused(array $args, string $input, string $message): void
    {
        self::assertSame([2, '', 'carve[usage]: ' . $message . "\n"], self::callCli($args, $input));
    }

    /**
     * @return array<string, array{array<string>, array<string>, string}>
     */
    public static function equalFlags(): array
    {
        $rules = '{"deprecated-bare-underline":"on"}';
        $tree = self::callCli(['ast'], self::TABLE)[1];

        return [
            'lint rules' => [['lint', '--option', 'rules=' . $rules], ['lint', '--rules', $rules], "x_y_ and _a_\n"],
            'fix rules' => [['fix', '--option', 'rules=' . $rules], ['fix', '--rules', $rules], "x_y_ and _a_\n"],
            'lint upgrade' => [['lint', '--option', 'upgrade=true'], ['lint', '--upgrade'], "x_y_ and _a_\n"],
            'lint platforms' => [
                ['lint', '--option', 'platforms=["github"]'], ['lint', '--platforms', '["github"]'], "see #12\n",
            ],
            'fmt alignTables' => [['fmt', '--option', 'alignTables=true'], ['fmt', '--align-tables'], self::TABLE],
            'fmt normalize' => [['fmt', '--option', 'normalize=true'], ['fmt', '--normalize'], "1. a\n1. b\n"],
            'fmt from-ast alignTables' => [
                ['fmt', '--from-ast', '--option', 'alignTables=true'], ['fmt', '--from-ast', '--align-tables'], $tree,
            ],
        ];
    }

    /**
     * @param array<string> $args
     * @param array<string> $flags
     * @param string $input
     */
    #[DataProvider('equalFlags')]
    public function testANamedOptionActsAsItsFlag(array $args, array $flags, string $input): void
    {
        self::assertSame(self::callCli($flags, $input), self::callCli($args, $input));
        $bare = array_slice($args, 0, (int)array_search('--option', $args, true));
        self::assertNotSame(self::callCli($bare, $input), self::callCli($args, $input), 'the input shows no effect');
    }

    public function testTheLastOfAFlagAndItsOptionWins(): void
    {
        $plain = self::callCli(['fmt'], self::TABLE);
        self::assertSame($plain, self::callCli(['fmt', '--option', 'alignTables=true', '--no-align-tables'], self::TABLE));
        self::assertSame($plain, self::callCli(['fmt', '--align-tables', '--option', 'alignTables=false'], self::TABLE));
    }

    public function testANamedExtensionListRefusesTheExtensionFlags(): void
    {
        foreach (['extensions=[]' => 'extensions', 'renderers={}' => 'renderers'] as $setting => $name) {
            foreach ([['--extensions', '["carve.wiki"]'], ['--extension-options', '{}']] as $flag) {
                $message = "carve[usage]: --option {$name} cannot be combined with --extensions or --extension-options\n";
                self::assertSame([2, '', $message], self::callCli(['render', ...$flag, '--option', $setting], "a\n"));
                self::assertSame([2, '', $message], self::callCli(['render', '--option', $setting, ...$flag], "a\n"));
            }
        }
    }

    public function testLintReadsRulesFromTheOption(): void
    {
        self::assertSame(
            [
                1,
                '<stdin>:1:10: warning deprecated-bare-underline A bare underscore pair is text in 0.2. Write the braced '
                . "underline, or the slash pair for emphasis.\n",
                '',
            ],
            self::callCli(['lint', '--option', 'rules={"deprecated-bare-underline":"on"}'], "x_y_ and _a_\n"),
        );
    }

    /**
     * @param array<string> $args
     * @param string $input
     *
     * @return array{int, string, string}
     */
    private static function callCli(array $args, string $input): array
    {
        $in = fopen('php://memory', 'r+');
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        self::assertIsResource($in);
        self::assertIsResource($out);
        self::assertIsResource($err);
        fwrite($in, $input);
        rewind($in);
        $status = Command::main($args, $in, $out, $err);
        rewind($out);
        rewind($err);

        return [$status, (string)stream_get_contents($out), (string)stream_get_contents($err)];
    }
}
