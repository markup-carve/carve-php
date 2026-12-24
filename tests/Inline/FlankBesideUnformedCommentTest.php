<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Inline;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

/**
 * C2-I-026 with C2-B-138: a delimiter looks past a braced comment only where one forms, and none forms across a
 * comment-only line.
 */
final class FlankBesideUnformedCommentTest extends TestCase
{
    public function testAnOpenerInFrontOfAnUnformedCommentOpens(): void
    {
        $this->assertSame("<p>x <strong>{%\nb</strong> %}</p>", Carve::render("x *{%\n %% a\nb* %}"));
        $this->assertSame("<p>x <em>{%\nb</em> %}</p>", Carve::render("x /{%\n%% a\nb/ %}"));
    }

    public function testAFormedCommentIsStillSkipped(): void
    {
        $this->assertSame('<p>x * b*</p>', Carve::render('x *{% a %} b*'));
        $this->assertSame('<p>x <strong>b</strong></p>', Carve::render("x *{% a\nc %}b*"));
    }
}
