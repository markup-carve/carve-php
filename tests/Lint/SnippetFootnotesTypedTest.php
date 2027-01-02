<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Include\IncludeFailure;
use MarkupCarve\Carve\Include\IncludeRequest;
use MarkupCarve\Carve\Include\IncludeResponse;
use MarkupCarve\Carve\Lint\SnippetFootnotes;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Snippet\Expander;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SnippetFootnotesTypedTest extends TestCase
{
    /**
     * @return array<string, array{string, array<string, string>, list<string>}>
     */
    public static function cases(): array
    {
        $chain = static function (int $links): string {
            $out = '';
            for ($i = 0; $i < $links; $i++) {
                $out .= '{$s' . $i . '}: {{ $s' . ($i + 1) . " }}\n\n";
            }

            return $out . '{$s' . $links . "}: [^n]\n\n{{ \$s0 }}\n\n[^n]: N\n";
        };

        return [
            'copy of a definition' => ["{\$s}: [^n]\n\n{{ \$s }}\n\n[^n]: Note\n", [], ["\0" . '22']],
            'unused definition marks nothing' => ["{\$s}: [^n]\n\n[^n]: Note\n", [], []],
            'note reached from a used note' => [
                "{\$s}: [^a]\n\n{{ \$s }}\n\n[^a]: see [^b]\n\n[^b]: B\n",
                [],
                ["\0" . '22', "\0" . '38'],
            ],
            'cycle' => ["{\$s}: {{ \$s }} [^n]\n\n{{ \$s }}\n\n[^n]: N\n", [], ["\0" . '31']],
            'sixteen copies deep' => [$chain(15), [], ["\0" . '306']],
            'seventeen copies deep' => [$chain(16), [], []],
            'copy resolves in the definition file' => [
                "[^n]: Parent\n\n{{ child.crv }}\n",
                ['child.crv' => "{\$s}: [^n]\n\n{{ \$s }}\n"],
                ["\0" . '0'],
            ],
            'included definition used from a copy' => [
                "{{ child.crv }}\n",
                ['child.crv' => "{\$s}: [^n]\n\n{{ \$s }}\n\n[^n]: Child\n"],
                ["child.crv\0" . '22'],
            ],
            'unused included note marks nothing' => [
                "{{ child.crv @lines:3-3 }}\n",
                ['child.crv' => "[^n]: one {{ \$v }}[^m]\n\n[^m]: two\n"],
                [],
            ],
            'unused included note does not mark an outer one' => [
                "{{ child.crv }}\n\n[^o]: outer\n",
                ['child.crv' => "see\n\n[^k]: q[^o] {{ \$v }}\n"],
                [],
            ],
            'included note reached from a used one' => [
                "{{ child.crv }}\n\n[^o]: outer\n",
                ['child.crv' => "see[^k]\n\n[^k]: q[^o] {{ \$v }}\n"],
                ["\0" . '17', "child.crv\0" . '9'],
            ],
            'copy inside a used note' => [
                "see[^k]\n\n{{ child.crv }}\n\n[^k]: {{ \$v }}\n",
                ['child.crv' => "{\$v}: a[^m]\n\n[^m]: two\n"],
                ["\0" . '26', "child.crv\0" . '13'],
            ],
            'copy inside an included note that a copy uses' => [
                "{{ child.crv }}\n\nsee {{ \$w }}\n",
                ['child.crv' => "{\$w}: b[^k]\n\n[^k]: x {{ \$v }}\n\n[^m]: two\n\n{\$v}: a[^m]\n"],
                ["child.crv\0" . '13', "child.crv\0" . '31'],
            ],
        ];
    }

    /**
     * @param string $source
     * @param array<string, string> $files
     * @param list<string> $expected
     */
    #[DataProvider('cases')]
    public function testUsedDefinitions(string $source, array $files, array $expected): void
    {
        $resolver = static fn (IncludeRequest $request): IncludeResponse => isset($files[$request->path])
            ? new IncludeResponse($files[$request->path], $request->path)
            : new IncludeResponse(failure: IncludeFailure::NotFound);
        $options = $files === [] ? null : new Options(includes: new Includes($resolver));
        $used = array_keys(SnippetFootnotes::used(Carve::parse($source, $options)));
        sort($used);

        $this->assertSame($expected, $used);
    }

    /**
     * C2-N-094: a copy the node budget refuses marks nothing.
     */
    public function testRefusedCopyMarksNothing(): void
    {
        $source = "{\$s}: [^n]\n\n{{ \$s }}\n\n[^n]: Note\n";
        Expander::$testLimits = ['snippetNodes' => 0];
        try {
            $this->assertSame([], SnippetFootnotes::used(Carve::parse($source)));
        } finally {
            Expander::$testLimits = null;
        }
    }
}
