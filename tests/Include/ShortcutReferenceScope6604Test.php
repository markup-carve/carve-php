<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Include;

use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class ShortcutReferenceScope6604Test extends TestCase
{
    public function testShortcutLinkAndImageUseTheIncludingFilesDefinitions(): void
    {
        $files = ['a.crv' => "See [Foo] and ![Foo].\n"];
        $options = [

            'includes' => static fn (array $request): array => [
                'text' => $files[$request['path']],
                'id' => $request['path'],
            ],
        ];

        self::assertSame(
            '<p>See <a href="/p">Foo</a> and <img src="/p" alt="Foo">.</p>',
            Carve::render("{{ a.crv }}\n\n[Foo]: /p\n", ...Opts::render($options)),
        );
    }

    public function testNestedRepeatedIncludeUsesTheNearestDefinition(): void
    {
        $files = [
            'a.crv' => "{{ shared.crv }}\n\n[Foo]: /a\n",
            'b.crv' => "{{ shared.crv }}\n\n[Foo]: /b\n",
            'shared.crv' => "See [Foo].\n",
        ];
        $options = [

            'includes' => static fn (array $request): array => [
                'text' => $files[$request['path']],
                'id' => $request['path'],
            ],
        ];

        self::assertSame(
            "<p>See <a href=\"/a\">Foo</a>.</p>\n<p>See <a href=\"/b\">Foo</a>.</p>",
            Carve::render("{{ a.crv }}\n\n{{ b.crv }}\n", ...Opts::render($options)),
        );
    }

    public function testIncludedDefinitionWinsAndAnUnknownShortcutStaysText(): void
    {
        $files = ['a.crv' => "See [Foo] and [Bar].\n\n[Foo]: /inner\n"];
        $options = [

            'includes' => static fn (array $request): array => [
                'text' => $files[$request['path']],
                'id' => $request['path'],
            ],
        ];

        self::assertSame(
            '<p>See <a href="/inner">Foo</a> and [Bar].</p>',
            Carve::render("{{ a.crv }}\n\n[Foo]: /outer\n", ...Opts::render($options)),
        );
    }
}
