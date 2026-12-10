<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Ast\Generated\Text;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ClaimForm;
use MarkupCarve\Carve\Extension\ClaimRecord;
use MarkupCarve\Carve\Extension\ClaimReplay;
use MarkupCarve\Carve\Extension\ClaimSite;
use MarkupCarve\Carve\Extension\ClaimSource;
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

            /**
             * @return array<string, string>
             */
            public function divSource(Node $div, string $name): array
            {
                return [];
            }
        };

        return new Claim(ClaimForm::Inline, 'product', new ClaimSource(ClaimForm::Inline, 'product', $body), $site);
    }

    private static function text(?Node $node): ?string
    {
        return $node instanceof Text ? $node->value : null;
    }
}
