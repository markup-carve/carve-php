<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\Name;
use MarkupCarve\Carve\Option\Social;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Test\Support\WriterTree;
use MarkupCarve\Carve\Writer\RecordRead;
use MarkupCarve\Carve\Writer\State;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-081, C2-L-034 (carve#8684): a hard-break div with a name keeps it on its opener, so an extension claims it again.
 */
final class NamedHardBreakDiv8684Test extends TestCase
{
    /**
     * @var string
     */
    private const CLAIMED = "{.hardbreaks}\n::: details\nterm\\\n: para\n:::\n";

    #[DataProvider('formatted')]
    public function testFormatKeepsTheClaims(string $source, string $expected): void
    {
        $result = Carve::formatWithDiagnostics($source, self::options());

        $this->assertSame([$expected, []], [$result->source, $result->diagnostics]);
        $this->assertSame($expected, Carve::format($expected, self::options()));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function formatted(): iterable
    {
        yield 'a claimed div in a claimed div (CC-8905)' => [
            ":::: details\n{.hardbreaks}\n::: details\nterm\n: para\n:::\n::::\n",
            ":::: details\n" . self::CLAIMED . "::::\n",
        ];

        yield 'a titled div in a claimed hard-break div (CC-8891)' => [
            "{.hardbreaks}\n:::: details\n{.hardbreaks}\n::: box \"t\"\na\nb\n:::\n::::\n",
            "{.hardbreaks}\n:::: details\n{.hardbreaks}\n::: box \"t\"\na\\\nb\n:::\n::::\n",
        ];

        $opener = "{.details}\n::: \\\nterm\n: para\n:::\n";

        yield 'an authored opener below a claimable class (CC-8909)' => [$opener, $opener];
        yield 'the same inside a claimed div (CC-8910)' => [":::: spoiler\n$opener::::\n", ":::: spoiler\n$opener::::\n"];

        $item = ":::: spoiler\n- x\n\n  {.details}\n  ::: \\\n  a\n  b\n  :::\n::::\n";

        yield 'the same inside a list item of a claimed div' => [$item, $item];

        $comment = "{.hardbreaks}\n::: details\na %% c\nb\n:::\n";

        yield 'a line comment before the break' => [$comment, $comment];
    }

    /**
     * CC-8814, CC-8906. A mention resolver takes the claims through the engine tree.
     */
    public function testTheRecordsHoldTheName(): void
    {
        foreach (['details', 'spoiler'] as $outer) {
            $source = ":::: $outer\n{.hardbreaks}\n::: details\nterm\n: para\n:::\n::::\n";
            $this->assertSame([self::CLAIMED, "term\\\n: para\n"], self::bodies($source, self::options()));
        }
        $opener = "{.details}\n::: \\\na\nb\n:::\n";
        $this->assertSame([$opener], self::bodies(":::: spoiler\n$opener::::\n", self::options()));
    }

    public function testTheEngineTreeRendersTheSameClaims(): void
    {
        $source = ":::: spoiler\n{.hardbreaks}\n::: details\na\nb\n:::\n\n{.details}\n::: \\\na\nb\n:::\n::::\n";
        $social = new Social(resolveMention: static fn (): ?string => null);

        $this->assertSame(
            Carve::render($source, self::options()),
            Carve::render($source, new Options(extensions: [Name::Details, Name::Spoiler], social: $social)),
        );
    }

    /**
     * CC-405, CC-8907, CC-8908.
     *
     * @param array<string> $classes
     * @param string $expected
     */
    #[DataProvider('supplied')]
    public function testASuppliedDivTakesTheOpenerOnlyWithoutAName(array $classes, string $expected): void
    {
        $content = [['type' => 'text', 'value' => 'a'], ['type' => 'hard_break'], ['type' => 'text', 'value' => 'b']];
        $div = [
            'type' => 'div',
            'attrs' => ['classes' => $classes],
            'children' => [['type' => 'paragraph', 'children' => $content]],
        ];
        $result = Carve::writeWithDiagnostics(WriterTree::document(['type' => 'document', 'children' => [$div]]));

        $this->assertSame([$expected, []], [$result->source, $result->diagnostics]);
    }

    /**
     * @return iterable<string, array{array<string>, string}>
     */
    public static function supplied(): iterable
    {
        yield 'only the class' => [['hardbreaks'], "::: \\\na\nb\n:::\n"];
        yield 'a reserved kind is no name' => [['note', 'hardbreaks'], "{.note}\n::: \\\na\nb\n:::\n"];
        yield 'a name' => [['box', 'hardbreaks'], "{.hardbreaks}\n::: box\na\\\nb\n:::\n"];
        yield 'a name and a class' => [['box', 'x', 'hardbreaks'], "{.x .hardbreaks}\n::: box\na\\\nb\n:::\n"];
    }

    /**
     * C2-X-023 (CC-8911, CC-8912): a record is compared in the forms of its own text.
     */
    #[DataProvider('records')]
    public function testAWriterWithoutTheExtensionKeepsTheRecord(string $source): void
    {
        $result = Carve::writeWithDiagnostics(Carve::parse($source, self::options()));

        $this->assertSame([$source, []], [$result->source, $result->diagnostics]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function records(): iterable
    {
        yield 'class form' => [self::CLAIMED];
        yield 'nested class form' => [":::: details\n" . self::CLAIMED . "::::\n"];
        yield 'opener below a class' => [":::: spoiler\n{.details}\n::: \\\nterm\n: para\n:::\n::::\n"];
        yield 'a longer run than needed' => ["{.hardbreaks}\n:::: details \"t\"\na\\\nb\n\n```\n:::\n```\n::::\n"];
    }

    public function testTheRecordAndItsFormsAreReadInOneParse(): void
    {
        $body = "::: \\\na\\\nb\n:::\n";
        foreach (["a\n", $body] as $inside) {
            $state = new State([], false, false);
            (new RecordRead('div', ['details'], ":::: details\n" . $inside . "::::\n"))->read($state, '/children/0');
            $this->assertSame(1, $state->extensionReadBackParses);
        }
        [, $forms] = (new RecordRead('div', ['details'], ":::: details\n" . $body . "::::\n"))->read(null, '/children/0');
        $this->assertCount(1, $forms->nodes ?? []);
    }

    private static function options(): Options
    {
        return new Options(extensions: [Name::Details, Name::Spoiler]);
    }

    /**
     * @return list<string|null>
     */
    private static function bodies(string $source, Options $options): array
    {
        $found = [];
        foreach ((new NodeWalker(Carve::parse($source, $options)))->walk() as $node) {
            if ($node instanceof BlockExtension) {
                $found[] = $node->source?->body;
            }
        }

        return $found;
    }
}
