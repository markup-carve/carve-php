<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Include;

use MarkupCarve\Carve\Engine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * carve#8427 (C2-N-042, C2-N-072, C2-A-037): the code block of a code include takes the whole attribute block of the
 * include, its language too.
 */
final class CodeIncludeLanguage8427Test extends TestCase
{
    /**
     * @return array<string, array{string, string, string}>
     */
    public static function includes(): array
    {
        return [
            'empty file' => ["{:a}\n{{ a @code }}", '', '<pre lang="a"><code></code></pre>'],
            'content' => ["{:a}\n{{ a @code }}", "x\ny\n", "<pre lang=\"a\"><code>x\ny\n</code></pre>"],
            'code language' => [
                "{#i :a}\n{{ a @code:js }}",
                "x\n",
                "<pre id=\"i\" lang=\"a\"><code class=\"language-js\">x\n</code></pre>",
            ],
            'line selection' => ["{:a}\n{{ a @code @lines:2-2 }}", "x\ny\n", "<pre lang=\"a\"><code>y\n</code></pre>"],
        ];
    }

    #[DataProvider('includes')]
    public function testCodeTakesTheLanguage(string $source, string $file, string $html): void
    {
        $options = ['includes' => ['resolver' => static fn (array $request): array => ['text' => $file, 'id' => $request['path']]]];

        self::assertSame($html, Engine::render($source, $options));
        self::assertStringContainsString('"lang":"a","pos"', Engine::encodeTree(Engine::parse($source, $options)));
    }
}
