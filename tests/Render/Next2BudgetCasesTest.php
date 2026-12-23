<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Render;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\ClauseCaseFiles;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class Next2BudgetCasesTest extends TestCase
{
    public function testBudgetDiagnosticCarriesItsAllowance(): void
    {
        $spec = ClauseCaseFiles::read();
        foreach ($spec as $case) {
            if (!in_array($case['id'], ['CC-590', 'CC-661'], true)) {
                continue;
            }
            $result = Carve::renderWithDiagnostics(Opts::doc($case['tree'] ?? $case['input']));
            $budget = array_values(array_filter(
                $result->diagnostics,
                static fn ($entry): bool => $entry->code->value === 'derived-text-budget',
            ));
            self::assertCount(1, $budget, $case['id']);
            self::assertStringContainsString('1000000 bytes', $budget[0]->message, $case['id']);
        }
    }
}
