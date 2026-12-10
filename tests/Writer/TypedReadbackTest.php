<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Test\Support\EngineOracleOutputs;
use MarkupCarve\Carve\Writer\CompareSession;
use MarkupCarve\Carve\Writer\ReadbackScope;
use MarkupCarve\Carve\Writer\RepairPlanner;
use MarkupCarve\Carve\Writer\TextWriteContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The writer reads its candidates back through the typed parse: the readonly read-back, its array form and its
 * fingerprints agree with the engine read-back they replace.
 */
final class TypedReadbackTest extends TestCase
{
    use EngineOracleOutputs;

    /**
     * @return array<string, array{string}>
     */
    public static function sources(): array
    {
        return [
            'paragraph' => ["Some *strong* and _emphasis_ with [a link](/u) and `code`.\n"],
            'nested containers' => ["> - a\n>   - b\n>\n> ::: note\n> c\n> :::\n"],
            'spanned table' => ["| a | b |\n|-- | c |\n"],
            'captioned figure' => ["![a](a.png)\n^ The caption\n"],
            'references' => ["[x][k] and HTML\n\n[k]: /u\n\n*[HTML]: Hyper Text\n"],
            'footnotes' => ["Text[^n] here.\n\n[^n]: The note.\n"],
            'attributes' => ["{#id .cls k=v}\n# Heading\n\nA [span]{.x} here.\n"],
            'smart punctuation' => ["\"Quoted\" -- and --- dashes...\n"],
            'math and raw' => ["$`a + b` and $$`c`\n\n``` =html\n<b>x</b>\n```\n"],
            'empty' => [''],
        ];
    }

    #[DataProvider('sources')]
    public function testTheArrayFormIsTheEngineReadBack(string $source): void
    {
        $compare = new CompareSession(new TextWriteContext());
        $engine = self::kinds($this->engineOutput());

        $this->assertTrue(TreeEquality::same($engine, $compare->tree($compare->read($source))));
    }

    #[DataProvider('sources')]
    public function testThePrintsAreThoseOfTheEngineReadBack(string $source): void
    {
        $compare = new CompareSession(new TextWriteContext());
        $read = $compare->read($source);
        $engine = self::kinds($this->engineOutput());

        $this->assertSame(TreeEquality::fingerprint($engine), $compare->print($read));
        $this->assertSame(
            TreeEquality::fingerprintParts($engine, array_fill_keys(RepairPlanner::INLINE_CONTAINERS, true)),
            $compare->parts($read),
        );
        $this->assertSame(TreeEquality::fingerprint($engine), $compare->print($compare->unpositioned($source)));
    }

    public function testAScopedReadTakesTheLinkKeysAndAbbreviationsOfItsDocument(): void
    {
        $source = "[x][k] and HTML\n";
        $scope = new ReadbackScope(['k' => true], ['HTML' => 'Hyper Text'], false);
        $compare = new CompareSession(new TextWriteContext());
        $engine = self::kinds($this->engineOutput());
        $read = $compare->read($source, scope: $scope);

        $this->assertTrue(TreeEquality::same($engine, $compare->tree($read)));
        $this->assertNotSame($compare->print($compare->read($source)), $compare->print($read));
    }

    public function testAMemoizedReadIsTheSameTreeAndKeepsItsArrayForm(): void
    {
        $compare = new CompareSession(new TextWriteContext());
        $compare->memoized(function () use ($compare): void {
            $read = $compare->read("a *b*\n");
            $this->assertSame($read, $compare->read("a *b*\n"));
            $this->assertSame($compare->tree($read), $compare->tree($compare->read("a *b*\n")));
        });
    }

    /**
     * The stored read-back with its kinds as `NodeType` cases again, as `ReadonlyInput(kinds: true)` writes them.
     *
     * @param array<mixed> $tree
     *
     * @return array<mixed>
     */
    private static function kinds(array $tree): array
    {
        foreach ($tree as $key => $value) {
            if ($key === 'type' && is_string($value)) {
                $tree[$key] = NodeType::from($value);
            } elseif (is_array($value)) {
                $tree[$key] = self::kinds($value);
            }
        }

        return $tree;
    }
}
