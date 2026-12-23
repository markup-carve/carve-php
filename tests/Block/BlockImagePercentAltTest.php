<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Block;

use MarkupCarve\Carve\Ast\Enum\ParagraphRole;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-B-197, C2-I-074 (carve#8544): percent signs in the alternative text open no comment, and the block line ends the
 * image where the inline scan does.
 */
final class BlockImagePercentAltTest extends TestCase
{
    /**
     * @return array<string, array{string, \MarkupCarve\Carve\Ast\Enum\ParagraphRole|null}>
     */
    public static function lines(): array
    {
        return [
            'CC-8643' => ["![ %%^[[^][^][]\n", ParagraphRole::Image],
            'closed note' => ["![ %%^[a]](u)\n", ParagraphRole::Image],
            'plain' => ["![a %% b](u)\n", ParagraphRole::Image],
            'text behind the image' => ["![ %%^[[^][^][] x\n", null],
        ];
    }

    #[DataProvider('lines')]
    public function testRole(string $source, ?ParagraphRole $role): void
    {
        $paragraph = Carve::parse($source)->children[0];

        self::assertInstanceOf(Paragraph::class, $paragraph);
        self::assertSame($role, $paragraph->role);
    }
}
