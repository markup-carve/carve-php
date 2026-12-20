<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class ParseRulesTest extends TestCase
{
    public function testSelectBeforeIncludeCap(): void
    {
        $source = str_repeat("{{ missing.crv }}\n\n", 100) . "{{ ../x.crv }}\n";
        $options = Opts::of([
            'rules' => ['include-not-found' => 'off'],
            'includes' => static fn (array $request): array => [
                'error' => $request['path'] === '../x.crv' ? 'outside-root' : 'not-found',
            ],
        ]);
        $entries = Carve::lint($source, $options);
        self::assertCount(1, $entries);
        self::assertSame('include-outside-root', $entries[0]->code->value);
        self::assertEquals($entries, Carve::lint(Carve::prepareLint($source, $options)));
    }

    public function testDisableNoResolver(): void
    {
        self::assertSame([], Carve::lint('{{ a.crv }}', Opts::of(['rules' => ['include-no-resolver' => 'off']])));
    }

    public function testDisabledDuplicateStillIdentifiesTheLosingDefinition(): void
    {
        $options = Opts::of([
            'rules' => ['duplicate-snippet' => 'off'],
            'includes' => static fn (): array => ['id' => 'c.crv', 'text' => '{$x}: B'],
        ]);
        $entries = Carve::lint('{$x}: A' . "\n\n{{ c.crv }}\n", $options);
        self::assertCount(1, $entries);
        self::assertSame('unused-snippet', $entries[0]->code->value);
    }
}
