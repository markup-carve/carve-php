<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * markup-carve/carve#6943: a supplied tree and its parsed source take the escapes of C2-W-088, C2-W-125 and C2-W-146,
 * as carve-js writes them. The first twelve rows are the ticket's migrated trees, from the 0.1 corpus rows
 * `533-a-braced-span-cannot-close-beyond-its-bracket-run-7..9`, `719-...-2`, `735-...-3`, `776-...-4`, `780-...-11`,
 * `831-...`, `854-...-2` and `-3`, and the `docs/includes.md` and `docs/recipes.md` samples.
 */
final class MigratedTreeEscapeParityTest extends TestCase
{
    /**
     * The `write()` form of a supplied tree, which keeps the local layers until carve-php#7210, where it differs
     * from the carve-js form that `format()` writes.
     *
     * @var array<string, string>
     */
    private const SUPPLIED_TREE_WRITE = [
        'includes.md code include' => "\\{{ src/server.js\\@region:start \\@code:js }}\n",
    ];

    /**
     * @return array<string, array{string}>
     */
    public static function cases(): array
    {
        return [
            '533-7 strike in a bracket run' => ["[\\{\\~a]~}\n"],
            '533-8 underline in a bracket run' => ["[\\{\\_a]_}\n"],
            '533-9 highlight in a bracket run' => ["[\\{\\=a]=}\n"],
            'includes.md code include' => ["\\{{ src/server.js@region:start \\@code:js }}\n"],
            'recipes.md attributed include' => ["{.scroll style=\"--carve-scroll-lines: 20\"}\n\\{{ src/example.js \\@code:js }}\n"],
            '719-2 star after a soft break' => ["{*{/\\*/\n/\\*/}*}\n"],
            '735-3 include braces in strong' => ["*before {{ data/p2.csv \\@lines:2-1 }} after*\n"],
            '776-4 brace behind an underline' => ["{_*a*{t=_} b/\\{t=c_}} b/{t=c_}\n"],
            '780-11 braced opener in highlight text' => ["={_a=\\{c} b_}\n"],
            '831 include braces before a backtick' => ["*{{ `\\@lines:1 }}ter*\n"],
            '854-2 quoted code include' => ["> \\{{ a \\@code:a,b }}\n"],
            '854-3 quoted include with an underscore' => ["> \\{{ \\_a_ \\@code:js }}\n"],
            'braced strike alone' => ["\\{\\~a~}\n"],
            'brace before an escaped sigil in strong' => ["*{{\\@code:js*\n"],
            'brace block with an escaped mention' => ["*a {b \\@x} c*\n"],
            'brace block with an escaped emoji name' => ["*a { b \\:x\\: } c*\n"],
            'brace swallowing the underline closer' => ["{_a b/\\{t=c_}} b/{t=c_}\n"],
        ];
    }

    #[DataProvider('cases')]
    public function testSuppliedTree(string $canonical): void
    {
        /** @var array<string, mixed> $tree */
        $tree = json_decode(Carve::encodeTree(Carve::parse($canonical)), true);
        $this->assertSame(self::SUPPLIED_TREE_WRITE[$this->dataName()] ?? $canonical, Carve::write(Opts::doc($tree)));
    }

    #[DataProvider('cases')]
    public function testParsedSource(string $canonical): void
    {
        $this->assertSame($canonical, Carve::format($canonical));
    }
}
