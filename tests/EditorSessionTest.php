<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test;

use InvalidArgumentException;
use MarkupCarve\Carve\Ast\EditorChange;
use MarkupCarve\Carve\Ast\EditorSnapshot;
use MarkupCarve\Carve\Ast\EditorToken;
use MarkupCarve\Carve\Ast\EditorTokenRole;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\TestCase;

final class EditorSessionTest extends TestCase
{
    public function testSyntaxTokensUseByteRanges(): void
    {
        $source = "😀\n\n{#hero}\n### Head\n\n[label](https://example.com)\n";
        $nodes = Carve::createEditorSession($source)->snapshot()->nodes;
        $tokens = [];
        foreach ($nodes as $node) {
            foreach ($node->tokens as $token) {
                $tokens[] = [$token->role->value, substr($source, $token->startOffset, $token->endOffset - $token->startOffset)];
            }
        }
        self::assertContains(['attribute', '{#hero}'], $tokens);
        self::assertContains(['block-marker', '### '], $tokens);
        self::assertContains(['destination', 'https://example.com'], $tokens);
    }

    public function testAttributeTokensAcrossLineEndings(): void
    {
        foreach (["\n", "\r\n"] as $ending) {
            $source = '{.a}' . $ending . '# Head' . $ending;
            $nodes = Carve::createEditorSession($source)->snapshot()->nodes;
            $tokens = [];
            foreach ($nodes as $node) {
                $tokens = array_merge($tokens, $node->tokens);
            }
            self::assertContainsEquals(new EditorToken(EditorTokenRole::Attribute, 0, 4), $tokens);
        }
    }

    public function testUtf8ByteChangesAndStructuralFallbackMatchFreshParse(): void
    {
        $session = Carve::createEditorSession('😀 one');
        $before = $session->snapshot();
        $after = $session->update([new EditorChange(5, 8, 'two')]);
        self::assertSame('😀 one', $before->source);
        self::assertSame('😀 two', $after->source);
        self::assertSame(1, $after->revision);
        self::assertFalse($after->reusedPreviousTree);
        self::assertSame(Carve::encodeTree(Carve::parse('😀 two')), Carve::encodeTree($after->tree));
        self::assertContains('/children/0/children/0', $after->changedPaths ?? []);
    }

    public function testBatchedChangesAndInvalidChanges(): void
    {
        $session = Carve::createEditorSession("one\n\ntwo\n\nthree");
        $after = $session->update([
            new EditorChange(0, 0, 'A'),
            new EditorChange(0, 3, 'ONE'),
            new EditorChange(10, 15, 'four'),
        ]);
        self::assertSame(Carve::encodeTree(Carve::parse($after->source)), Carve::encodeTree($after->tree));
        $before = $session->snapshot();
        foreach ([[new EditorChange(2, 1, '')], [new EditorChange(0, 0, "\xff")]] as $changes) {
            try {
                $session->update($changes);
                self::fail('Invalid changes were accepted.');
            } catch (InvalidArgumentException) {
                self::assertSame($before, $session->snapshot());
            }
        }
    }

    public function testPlainParagraphEditReusesOtherParagraphs(): void
    {
        $source = "first\n\nMiddle\n\nlast\n";
        $session = Carve::createEditorSession($source);
        $after = $session->update([new EditorChange(7, 13, 'Edited')]);
        self::assertTrue($after->reusedPreviousTree);
        self::assertLessThan(strlen($after->source), $after->parsedSourceBytes);
        self::assertSame(Carve::encodeTree(Carve::parse($after->source)), Carve::encodeTree($after->tree));
        self::assertSame(Carve::parseWithLayout($after->source)->layout->jsonSerialize(), $after->layout->jsonSerialize());
    }

    public function testUntouchedNodesKeepIdentityWhenMoved(): void
    {
        $prior = self::tree("first\n\nsecond\n");
        $prior['id'] = 'doc';
        $prior['children'][1]['id'] = 'second';
        $session = Carve::createEditorSession("first\n\nsecond\n", null, Opts::document($prior));
        $after = self::ast($session->update([new EditorChange(0, 0, "intro\n\n")]));
        self::assertSame('second', $after['children'][2]['id']);
        self::assertSame('doc', $after['id']);
        self::assertArrayNotHasKey('identity', json_decode((string)json_encode($session->snapshot()), true));
    }

    public function testDeletingAnIdenticalParagraphKeepsTheSurvivorsIdentity(): void
    {
        $prior = self::tree("same\n\nsame\n");
        $prior['children'][1]['id'] = 'survivor';
        $prior['children'][1]['children'][0]['id'] = 'survivor-text';
        $session = Carve::createEditorSession("same\n\nsame\n", null, Opts::document($prior));
        $after = self::ast($session->update([new EditorChange(0, 6, '')]));
        self::assertSame('survivor', $after['children'][0]['id']);
        self::assertSame('survivor-text', $after['children'][0]['children'][0]['id']);
    }

    /**
     * @return array<string, mixed>
     */
    private static function tree(string $source): array
    {
        return json_decode(Carve::encodeTree(Carve::parse($source)), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, mixed>
     */
    private static function ast(EditorSnapshot $snapshot): array
    {
        return json_decode(Carve::encodeTree($snapshot->tree), true, 512, JSON_THROW_ON_ERROR);
    }

    public function testRepeatedPlainEditsStayFresh(): void
    {
        $session = Carve::createEditorSession("first\n\ntext\n\nlast");
        for ($index = 0; $index < 20; $index++) {
            $source = $session->snapshot()->source;
            $end = strpos($source, "\n", 7);
            self::assertNotFalse($end);
            $after = $session->update([new EditorChange(7, $end, 'paragraph ' . $index)]);
            self::assertTrue($after->reusedPreviousTree);
            self::assertSame(Carve::encodeTree(Carve::parse($after->source)), Carve::encodeTree($after->tree));
            self::assertSame(Carve::parseWithLayout($after->source)->layout->jsonSerialize(), $after->layout->jsonSerialize());
        }
    }

    public function testClauseCasesMatchFreshParseAtEveryByteOffset(): void
    {
        foreach (ClauseCasesTest::cases() as [$row]) {
            self::assertIsString($row['input'] ?? null);
            $source = $row['input'];
            $length = strlen($source);
            for ($at = 0; $at <= $length; $at++) {
                if ($at < $length && (ord($source[$at]) & 0xc0) === 0x80) {
                    continue;
                }
                $session = Carve::createEditorSession($source);
                $inserted = $session->update([new EditorChange($at, $at, 'x')]);
                self::assertSame(Carve::encodeTree(Carve::parse($inserted->source)), Carve::encodeTree($inserted->tree));
                if ($at === $length) {
                    continue;
                }
                $end = $at + 1;
                while ($end < $length && (ord($source[$end]) & 0xc0) === 0x80) {
                    $end++;
                }
                $session = Carve::createEditorSession($source);
                $deleted = $session->update([new EditorChange($at, $end, '')]);
                self::assertSame(Carve::encodeTree(Carve::parse($deleted->source)), Carve::encodeTree($deleted->tree));
            }
        }
    }
}
