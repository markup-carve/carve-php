<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-A-175: the text of a ruby without a spelling reads back as the same text without the ruby.
 */
final class RubyPairTextKinds8612Test extends TestCase
{
    /**
     * @var array
     */
    private const TEXTS = [
        '*b*', ':wiki[x]', '`c`', '[a]', '{=m=}', '<x:y>', '"q"', 'a--b', '_*x*_', '*b',
        'x*', '`', '^[n', '![i', '#t', '@m',
        '{%c%}', "'s'", 'a/b/', '{+i+}', '$`m`',
    ];

    /**
     * @return array<string, array{string}>
     */
    public static function texts(): array
    {
        return array_combine(self::TEXTS, array_map(static fn (string $text): array => [$text], self::TEXTS));
    }

    #[DataProvider('texts')]
    public function testPairTextReadsBackAsText(string $base): void
    {
        foreach ([...self::TEXTS, 'y'] as $annotation) {
            $ruby = Carve::writeWithDiagnostics($this->paragraph([
                'type' => 'ruby',
                'pairs' => [
                    [
                        'type' => 'ruby_pair',
                        'base' => [['type' => 'text', 'value' => $base]],
                        'annotation' => [['type' => 'text', 'value' => $annotation]],
                    ],
                ],
            ]))->source;
            $plain = Carve::write($this->paragraph(['type' => 'text', 'value' => "{$base}({$annotation})"]));

            self::assertSame(Carve::render($plain), Carve::render($ruby), $ruby);
        }
    }

    /**
     * The bracket of the pair text and the parenthesis of the annotation must not close the link around them.
     */
    public function testLinkAroundExtensionTextKeepsItsDestination(): void
    {
        $written = Carve::writeWithDiagnostics($this->paragraph([
            'type' => 'link',
            'href' => '/u',
            'children' => [
                [
                    'type' => 'ruby',
                    'pairs' => [
                        [
                            'type' => 'ruby_pair',
                            'base' => [['type' => 'text', 'value' => ':wiki[x]']],
                            'annotation' => [['type' => 'text', 'value' => 'y']],
                        ],
                    ],
                ],
            ],
        ]));

        self::assertSame("[\\:wiki\\[x\\](y)](/u)\n", $written->source);
        self::assertCount(1, $written->diagnostics);
    }

    /**
     * @param array<string, mixed> $inline
     */
    private function paragraph(array $inline): Document
    {
        return Carve::decodeTree(json_encode([
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [['type' => 'paragraph', 'children' => [$inline]]],
        ], JSON_THROW_ON_ERROR));
    }
}
