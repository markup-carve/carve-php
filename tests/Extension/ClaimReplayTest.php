<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Enum\InlineExtensionForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Value\BlockExtensionSource;
use MarkupCarve\Carve\Ast\Value\InlineExtensionSource;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ClaimRecord;
use MarkupCarve\Carve\Extension\ClaimReplay;
use MarkupCarve\Carve\Extension\ClaimSite;
use MarkupCarve\Carve\Extension\ClosureTransform;
use PHPUnit\Framework\TestCase;

final class ClaimReplayTest extends TestCase
{
    public function testTheReplayGivesEachRecordedCallOnceWhateverTheOrderOfTheClaims(): void
    {
        $first = new ClosureTransform(static fn (Claim $claim): ?Node => null);
        $second = new ClosureTransform(static fn (Claim $claim): ?Node => null);
        $replay = new ClaimReplay([
            new ClaimRecord($first, self::claim('a'), new Text('A1')),
            new ClaimRecord($second, self::claim('b'), null),
            new ClaimRecord($first, self::claim('a'), new Text('A2')),
        ]);

        self::assertNotNull($replay->next($second, self::claim('b')));
        self::assertNull($replay->next($second, self::claim('a')), 'another transform');
        self::assertNull($replay->next($first, self::claim('c')), 'another claim');
        self::assertSame('A1', self::text($replay->next($first, self::claim('a'))?->result));
        self::assertSame('A2', self::text($replay->next($first, self::claim('a'))?->result));
        self::assertNull($replay->next($first, self::claim('a')), 'replayed already');
        self::assertNull($replay->next($second, self::claim('b')), 'replayed already');
    }

    private static function claim(string $body): Claim
    {
        $site = new class implements ClaimSite {
            public function node(): Node
            {
                return new Text('x');
            }

            public function divName(Node $div): ?string
            {
                return null;
            }

            public function divSource(Node $div, string $name): BlockExtensionSource
            {
                return new BlockExtensionSource(BlockExtensionForm::Div, $name, '');
            }
        };

        $source = new InlineExtensionSource(InlineExtensionForm::Inline, 'product', $body);

        return new Claim(InlineExtensionForm::Inline, 'product', $source, $site);
    }

    private static function text(?Node $node): ?string
    {
        return $node instanceof Text ? $node->value : null;
    }
}
