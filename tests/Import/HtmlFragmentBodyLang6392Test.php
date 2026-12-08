<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#6392: C2-M-004 keeps the `lang` and `dir` of a body opener in a fragment, which the writer reports as
 * unspellable (C2-W-117).
 */
final class HtmlFragmentBodyLang6392Test extends TestCase
{
    /**
     * @return array<string, array{string, array<string>, array<string>}>
     */
    public static function cases(): array
    {
        return [
            'lang' => ['<body lang="de"><p>a</p></body>', ['field-unspellable'], ['/lang']],
            'lang and dir' => ['<body dir="rtl" lang="de"><p>a</p>', ['field-unspellable', 'field-unspellable'], ['/lang', '/dir']],
            'body opener after a paragraph' => [
                '<p>x</p><body lang=de class=x>',
                ['import-attribute-dropped', 'field-unspellable'],
                ['', '/lang'],
            ],
            'empty lang' => ['<body lang=""><p>a</p>', [], []],
            'opener in a comment' => ['<!-- <body lang=de> --><p>a</p>', ['import-element-dropped'], ['']],
            'event handler' => ['<body onclick="x" lang=de><p>a</p>', ['field-unspellable'], ['/lang']],
        ];
    }

    /**
     * @param string $html
     * @param array<string> $codes
     * @param array<string> $paths
     */
    #[DataProvider('cases')]
    public function testReport(string $html, array $codes, array $paths): void
    {
        $result = Carve::importDocument($html);
        self::assertSame($codes, $result->codes());
        self::assertSame($paths, array_map(static fn ($d): string => (string)$d->path, $result->diagnostics));
    }

    public function testSource(): void
    {
        self::assertSame("a\n", Carve::importDocument('<body lang="de"><p>a</p></body>')->source);
    }
}
