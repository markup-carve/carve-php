<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ClaimRecord;
use MarkupCarve\Carve\Extension\ClaimReplay;
use MarkupCarve\Carve\Extension\ClaimSite;
use MarkupCarve\Carve\Extension\ClosureTransform;
use PHPUnit\Framework\TestCase;

final class ClaimReplayTest extends TestCase
{
    public function testTheReplayGivesTheRecordedCallsInOrderAndEndsAtTheFirstOtherClaim(): void
    {
        $first = new ClosureTransform(static fn (Claim $claim): ?Node => null);
        $second = new ClosureTransform(static fn (Claim $claim): ?Node => null);
        $a = self::claim('a');
        $b = self::claim('b');
        $replay = new ClaimReplay([
            new ClaimRecord($first, $a, new Text('A')),
            new ClaimRecord($second, $b, null),
            new ClaimRecord($first, self::claim('c'), new Text('C')),
        ]);

        self::assertSame('A', self::text($replay->next($first, self::claim('a'))?->result));
        self::assertNotNull($replay->next($second, self::claim('b')));
        self::assertNull($replay->next($second, self::claim('c')), 'another transform');
        self::assertNull($replay->next($first, self::claim('c')), 'the replay has ended');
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

            /**
             * @return array<string, string>
             */
            public function divSource(Node $div, string $name): array
            {
                return [];
            }
        };

        return new Claim('inline', 'product', ['form' => 'inline', 'name' => 'product', 'body' => $body], $site);
    }

    private static function text(?Node $node): ?string
    {
        return $node instanceof Text ? $node->value : null;
    }
}
