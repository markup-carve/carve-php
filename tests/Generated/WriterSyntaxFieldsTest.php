<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Generated;

use PHPUnit\Framework\TestCase;
use UnexpectedValueException;
use WriterSyntaxRow;

final class WriterSyntaxFieldsTest extends TestCase
{
    protected function setUp(): void
    {
        require_once dirname(__DIR__, 2) . '/scripts/WriterSyntaxRow.php';
    }

    public function testMalformedNameBeforeMatchIsRejected(): void
    {
        $data = (object)['rows' => [(object)['name' => false], (object)['name' => 'ok']]];
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('syntax.rows.0.name');
        (new WriterSyntaxRow($data, 'syntax'))->named('rows', 'ok');
    }

    public function testUnreplacedRunsNeedNoKind(): void
    {
        $rows = [(object)['replaced' => false], (object)['kind' => 'ellipsis', 'source' => '...']];
        $row = new WriterSyntaxRow((object)['runs' => $rows], 'smart');
        self::assertSame('...', $row->named('runs', 'ellipsis', 'kind')->text('source'));
    }

    public function testRangeEndpointsAndLiteralHyphen(): void
    {
        $data = (object)['not_last' => ['0-3', '-'], 'chars' => ['‘-’', '(']];
        $row = new WriterSyntaxRow($data, 'characters');
        self::assertSame('0123-', $row->ascii('not_last'));
        self::assertSame([0x2018, 0x2019, 40], $row->codePoints('chars'));
    }
}
