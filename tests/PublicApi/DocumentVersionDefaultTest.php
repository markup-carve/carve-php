<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use InvalidArgumentException;
use MarkupCarve\Carve\Ast\AstVersion;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Paragraph;
use MarkupCarve\Carve\Ast\Generated\Text;
use PHPUnit\Framework\TestCase;

final class DocumentVersionDefaultTest extends TestCase
{
    public function testHandBuiltDocumentUsesCurrentVersion(): void
    {
        $blocks = [new Paragraph([new Text('Hello')])];
        $document = new Document($blocks);

        self::assertSame($blocks, $document->children);
        self::assertSame(AstVersion::CURRENT, $document->astVersion);
    }

    public function testExplicitVersionRemainsAccepted(): void
    {
        self::assertSame('3.1', (new Document([], '3.1'))->astVersion);
    }

    public function testInvalidExplicitVersionIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid astVersion');

        new Document([], 'invalid');
    }
}
