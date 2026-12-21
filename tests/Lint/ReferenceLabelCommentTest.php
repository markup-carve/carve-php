<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Lint;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class ReferenceLabelCommentTest extends TestCase
{
    public function testMissingPairOrCloser(): void
    {
        foreach (['][ %%', '][ %%]', '[^a: %%', '[x][a %%', '[x][a %% b\]', '\[x][a %% b]', '[x]][a %% b]', '^[x][a %% b]'] as $source) {
            self::assertSame([], Carve::lint($source), $source);
        }
    }

    public function testCommentHidesCloser(): void
    {
        foreach (['[x][a %% b]', '[[x]][a %% b]', '[x][a \[ %% b]', '[^a %% b\] c]'] as $source) {
            self::assertSame('comment-in-reference-label', Carve::lint($source)[0]->code->value, $source);
        }
    }
}
