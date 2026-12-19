<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Generated;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Generated\WriterPositions as Position;
use PHPUnit\Framework\TestCase;
use WriterSyntaxGenerator;

final class WriterPositionsTest extends TestCase
{
    public function testPositionsMatchPinnedWriterAndReaderTables(): void
    {
        $root = dirname(__DIR__, 2);
        require_once $root . '/scripts/WriterSyntaxGenerator.php';
        $syntax = new WriterSyntaxGenerator($root . '/spec/data');
        self::assertSame($syntax->positions(), file_get_contents($root . '/src/Generated/WriterPositions.php'));
        foreach (array_keys(Tables::BRACED_MARKS) as $mark) {
            self::assertArrayHasKey('{' . $mark . $mark . '}', Position::EMPTY_PAIRS);
        }
        self::assertStringContainsString('=', Position::NON_KEY_MARKS);
        self::assertStringNotContainsString('=', Position::AFTER_CODE);
        self::assertStringNotContainsString('_', Position::NON_KEY_MARKS);
        self::assertMatchesRegularExpression(Position::PARTIAL_ATTRIBUTE, '_a.b:c=');
        self::assertDoesNotMatchRegularExpression(Position::PARTIAL_ATTRIBUTE, '.}');
    }

    public function testEdgesUseDistinctOwners(): void
    {
        self::assertContains(NodeType::RawInline, Position::RUN_START_KINDS);
        self::assertArrayNotHasKey(NodeType::RawInline->value, Position::RUN_END);
        self::assertContains(NodeType::Math, Position::RUN_END_KINDS);
        self::assertArrayNotHasKey(NodeType::Math->value, Position::RUN_START);
        self::assertContains(NodeType::Image, Position::CHAIN_OPENERS_KINDS);
        self::assertArrayNotHasKey(NodeType::Image->value, Position::NESTED_BARRIERS);
        self::assertContains(NodeType::InlineExtension, Position::NESTED_BARRIERS_KINDS);
        self::assertArrayNotHasKey(NodeType::InlineExtension->value, Position::CHAIN_OPENERS);
        self::assertArrayHasKey('@', Position::REFERENCE_PADDING);
        self::assertArrayNotHasKey('@', Position::DEFINITION_PADDING);
    }

    public function testTypedProbesUseTheSameNodesAsTheCompactWalker(): void
    {
        self::assertSame(array_keys(Position::BRACKETED), array_column(Position::BRACKETED_KINDS, 'value'));
        self::assertContains(NodeType::ListItem, Position::OPEN_CONTAINER_KINDS);
        self::assertNotContains(NodeType::BlockQuote, Position::OPEN_CONTAINER_KINDS);
        self::assertContains(NodeType::Paragraph, Position::CAPTION_FIRST_KINDS);
        self::assertContains(NodeType::Heading, Position::CAPTION_LATER_KINDS);
        self::assertNotContains(NodeType::Heading, Position::CAPTION_FIRST_KINDS);
    }

    public function testPairCandidatesRespectTableHeadersAndEscapes(): void
    {
        foreach (Position::PAIR_RULES as $mark) {
            self::assertMatchesRegularExpression(Position::PAIR_PATTERN, $mark);
            self::assertMatchesRegularExpression(Position::TABLE_PAIR_PATTERN, $mark);
        }
        self::assertDoesNotMatchRegularExpression(Position::TABLE_PAIR_PATTERN, '|= Name |= Qty |');
        self::assertMatchesRegularExpression(Position::TABLE_PAIR_PATTERN, '\\|= Name |');
        self::assertDoesNotMatchRegularExpression(Position::PAIR_PATTERN, '*a*');
    }

    public function testSlashCertificateHasABoundedTailAndSkipsUrls(): void
    {
        self::assertMatchesRegularExpression(Position::LEGACY_SLASH, '/a' . str_repeat('b', 80) . '/');
        self::assertDoesNotMatchRegularExpression(Position::LEGACY_SLASH, '/a' . str_repeat('b', 81) . '/');
        self::assertDoesNotMatchRegularExpression(Position::LEGACY_SLASH, ':/a/');
    }
}
