<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Lint\Linter;
use MarkupCarve\Carve\Test\Support\Corpus;
use MarkupCarve\Carve\Test\Support\Held;
use MarkupCarve\Carve\Test\Support\LintCaseAssertions;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-106: every rule of the catalog with an input that reports it and one that does not, both run with the same
 * options. The pairs come from the spec (`spec/conformance/lint-pairs.json`); a dataset is named by the rule id.
 */
final class LintRulesTest extends TestCase
{
    use LintCaseAssertions;

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function rules(): array
    {
        $out = [];
        // A pair newer than the pin replaces the pinned pair of its rule.
        $pairs = [...Corpus::file('conformance/lint-pairs.json')['pairs'], ...Corpus::file('ahead/lint-cases.json')['pairs']];
        foreach ($pairs as $pair) {
            $out[(string)$pair['rule']] = [$pair];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $pair
     *
     * @return void
     */
    #[DataProvider('rules')]
    public function testRule(array $pair): void
    {
        Held::run('lint-rules/' . $this->dataName(), function () use ($pair): void {
            $case = static fn (array $side, array $expected): array => [
                'id' => $side['case'],
                'input' => $side['input'],
                'options' => $pair['options'],
                'expected' => $expected,
            ] + (isset($side['files']) ? ['files' => $side['files']] : []);
            $this->checkLintCase($case($pair['trigger'], ['diagnostics' => $pair['trigger']['findings']]));
            $this->checkLintCase($case($pair['nearMiss'], ['notReported' => [$pair['rule']]]));
        });
    }

    public function testEveryCatalogRuleHasACase(): void
    {
        Held::run('lint-rules/catalog', function (): void {
            $ids = array_keys(self::rules());
            sort($ids);
            $catalog = array_keys(array_filter(Linter::catalog(), static fn (array $row): bool => $row['status'] !== 'void'));
            sort($catalog);
            $this->assertSame($catalog, array_values($ids));
        });
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function badOptions(): array
    {
        return [
            'platforms true' => [['platforms' => true]],
            'platforms string' => [['platforms' => 'github']],
            'platforms other' => [['platforms' => ['other']]],
            'rules list' => [['rules' => ['x']]],
            'rules value' => [['rules' => ['platform-mention-token' => true]]],
            'rules unknown' => [['rules' => ['unknown' => 'on']]],
            'unknown option' => [['strict' => true]],
        ];
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return void
     */
    #[DataProvider('badOptions')]
    public function testC2W109InvalidOptionsAreRefused(array $options): void
    {
        $this->expectException(CarveOptionError::class);
        Carve::lint('<', Opts::of($options));
    }

    public function testC2W109RuleStates(): void
    {
        // C2-W-156: a migration notice is off for a 0.2 document and on under the option `upgrade`.
        $this->assertNotContains('deprecated-bare-underline', self::codes('_x_'));
        $this->assertContains('deprecated-bare-underline', self::codes('_x_', ['upgrade' => true]));
        $this->assertNotContains('deprecated-bare-underline', self::codes('_x_', ['rules' => ['deprecated-bare-underline' => 'off']]));
        $this->assertNotContains('platform-mention-token', self::codes('See @bob.'));
        $this->assertContains('platform-mention-token', self::codes('See @bob.', ['platforms' => ['github']]));
        $options = ['platforms' => ['github'], 'rules' => ['platform-mention-token' => 'off']];
        $this->assertNotContains('platform-mention-token', self::codes('See @bob.', $options));
    }

    public function testC2B216ControlComments(): void
    {
        // C2-W-156: the rule under test is a migration notice, on here by id.
        $on = ['rules' => ['deprecated-bare-underline' => 'on']];
        $this->assertSame([], self::codes("_x_ %% carve-lint-disable-line\n", $on));
        $this->assertSame([], self::codes("%% carve-lint-disable-next-line deprecated-bare-underline\n_x_\n", $on));
        $this->assertSame(['deprecated-bare-underline'], self::codes("%% carve-lint-disable-next-line heading-level-skip\n_x_\n", $on));
        $this->assertSame(['deprecated-bare-underline'], self::codes("%% carve-lint-disable\n_x_\n%% carve-lint-enable\n_y_\n", $on));
        $twice = ['deprecated-bare-underline', 'deprecated-bare-underline'];
        $this->assertSame($twice, self::codes("%%  carve-lint-disable\n_x_\n_y_\n", $on));
        $this->assertSame([], self::codes("%% carve-lint-disable deprecated-bare-underline, heading-level-skip\n_x_\n", $on));
    }

    public function testC2W103FindingsAreInByteOrder(): void
    {
        $offsets = array_map(static fn (Diagnostic $d): int => $d->range?->startOffset, Carve::lint("😀 **bold**\n\n# H\n\n_x_"));
        $sorted = $offsets;
        sort($sorted);
        $this->assertSame($sorted, $offsets);
        $this->assertNotSame([], $offsets);
    }

    /**
     * @return array<string, array{0: string, 1: array<string, string>, 2: string, 3: array<array<mixed>>}>
     */
    public static function includes(): array
    {
        return [
            'C2-N-086 child' => [
                "Top.\n\n{{ child.crv }}", ['child.crv' => "One.\n\n[x]()\n"], 'empty-link-destination',
                [['child.crv', 6, 11, '/children/1/children/1/children/0']],
            ],
            'C2-N-087 once' => [
                "{{ child.crv }}\n\n{{ child.crv }}", ['child.crv' => "[x]()\n"], 'empty-link-destination',
                [['child.crv', 0, 5, '/children/0/children/0/children/0']],
            ],
            'C2-N-086 lines' => [
                '{{ child.crv @lines:3-3 }}', ['child.crv' => "[x]()\n\n[y]()\n"], 'empty-link-destination',
                [['child.crv', 7, 12, '/children/0/children/0/children/0']],
            ],
            'C2-N-086 section' => [
                '{{ child.crv #s }}', ['child.crv' => "[x]()\n\n{#s}\n[y]()\n\n[z]()\n"], 'empty-link-destination',
                [['child.crv', 12, 17, '/children/0/children/0/children/0']],
            ],
            'C2-N-086 code payload' => [
                "x\n\n{{ a.js @code @lines:2-3 }}", ['a.js' => "let \u{202E}a = 1\nlet \u{202E}b = 2\nlet c = 3\n"],
                'bidi-control-in-source', [['a.js', 17, 20, '/children/1/children/0']],
            ],
            'C2-N-085 no resolver' => ['{{ child.crv }}', [], 'empty-link-destination', []],
        ];
    }

    /**
     * @param string $source
     * @param array<string, string> $files
     * @param string $code
     * @param array<array<mixed>> $expected
     *
     * @return void
     */
    #[DataProvider('includes')]
    public function testC2N085IncludedFilesAreLinted(string $source, array $files, string $code, array $expected): void
    {
        $resolver = static fn (array $r): array => isset($files[$r['path']]) ? ['text' => $files[$r['path']], 'id' => $r['path']]
            : ['error' => 'not-found'];
        $found = [];
        foreach (Carve::lint($source, Opts::of(['includes' => $resolver])) as $d) {
            if ($d->code->value === $code && $d->file !== null) {
                $found[] = [$d->file, $d->range?->startOffset, $d->range?->endOffset, $d->path];
            }
        }
        $this->assertSame($expected, $found);
    }

    /**
     * @param string $source
     * @param array<string, mixed> $options
     *
     * @return array<string>
     */
    private static function codes(string $source, array $options = []): array
    {
        return array_map(static fn (Diagnostic $d): string => $d->code->value, Carve::lint($source, Opts::of($options)));
    }
}
