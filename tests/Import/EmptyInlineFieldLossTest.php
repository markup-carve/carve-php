<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-M-069: dropping an empty inline loses accepted lang and dir attributes, regardless of their tree fields.
 */
final class EmptyInlineFieldLossTest extends TestCase
{
    /**
     * @return array<string, array{string, array<string>}>
     */
    public static function shapes(): array
    {
        return [
            'code language' => ['<p>a<code lang="de"></code>b</p>', ['import-structure-repaired']],
            'emphasis language' => ['<p>a<em lang="de"></em>b</p>', ['import-structure-repaired']],
            'code direction' => ['<p>a<code dir="RTL"></code>b</p>', ['import-structure-repaired']],
            'emphasis direction' => ['<p>a<em dir="auto"></em>b</p>', ['import-structure-repaired']],
            'code invalid direction' => ['<p>a<code dir="sideways"></code>b</p>', ['import-attribute-dropped']],
            'code empty language' => ['<p>a<code lang=""></code>b</p>', []],
            'code plain' => ['<p>a<code></code>b</p>', []],
        ];
    }

    /**
     * @param string $html
     * @param array<string> $codes
     */
    #[DataProvider('shapes')]
    public function testDroppedEmptyInlineReportsAcceptedAttributeLoss(string $html, array $codes): void
    {
        $result = Carve::importDocument($html);

        self::assertSame("ab\n", $result->source);
        self::assertSame($codes, $result->codes());
    }
}
