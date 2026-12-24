<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\Standard;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-002, C2-I-024: in the class form of a hard-break block a line comment ends its line with the bare line ending, since
 * it would take a backslash. A claimed div keeps its claim then (carve#8674).
 */
final class ClaimedHardBreakComment8674Test extends TestCase
{
    #[DataProvider('sources')]
    public function testComesBackUnchanged(string $source): void
    {
        $options = new Options(extensions: [
            ...Standard::definitions('carve.details') ?? [],
            ...Standard::definitions('carve.spoiler') ?? [],
        ]);
        foreach ([$options, null] as $used) {
            $written = Carve::formatWithDiagnostics($source, $used);
            self::assertSame([$source, []], [$written->source, $written->diagnostics]);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function sources(): iterable
    {
        yield 'a title' => ["{.hardbreaks}\n::: spoiler \"t\"\na %% hi\nb\n:::\n"];
        yield 'two comments' => ["{.hardbreaks}\n::: spoiler \"t\"\na %% hi\nb %% ho\nc\n:::\n"];
        yield 'a label' => ["{.hardbreaks}\n::: details [L]\na %% hi\nb\n:::\n"];
        yield 'another class behind' => ["{.hardbreaks .k}\n::: details\na %% hi\nb\\\nc\n:::\n"];
        yield 'in an item' => ["{.hardbreaks}\n::: spoiler \"t\"\n- a %% hi\n  b\n:::\n"];
        yield 'in another claimed div' => [":::: details\n{.hardbreaks}\n::: box \"t\"\na %% x\nb\n:::\n::::\n"];
    }

    public function testASuppliedTreeKeepsTheBreak(): void
    {
        $source = "::: hardbreaks \"t\"\na %% hi\nb\\\nc\n:::\n";
        $written = Carve::writeWithDiagnostics(Carve::parse($source));

        self::assertSame([$source, []], [$written->source, $written->diagnostics]);
    }
}
