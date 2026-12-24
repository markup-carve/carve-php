<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Line;
use MarkupCarve\Carve\Ast\Node\LineBlock;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-117, C2-W-124: a line of a line block names each node that does not read back, and no other (carve#8712, carve#8731).
 */
final class LineBlockLosses8712Test extends TestCase
{
    /**
     * @param list<list<\MarkupCarve\Carve\Ast\InlineContent>> $lines
     * @param string $source
     * @param list<string> $losses The paths below the line block, without `children`.
     */
    #[DataProvider('blocks')]
    public function testNamesTheLostNodes(array $lines, string $source, array $losses): void
    {
        $block = new LineBlock(array_map(static fn (array $nodes): Line => new Line($nodes), $lines));
        $written = Carve::writeWithDiagnostics(new Document([$block]));
        $found = array_map(static function (Diagnostic $entry): string {
            self::assertSame('structure-unspellable', $entry->code->value);

            return str_replace('/children/', '/', substr((string)$entry->path, strlen('/children/0')));
        }, $written->diagnostics);

        self::assertSame(["::: |\n" . $source . "\n:::\n", $losses], [$written->source, $found]);
    }

    /**
     * @return iterable<string, array{list<list<\MarkupCarve\Carve\Ast\InlineContent>>, string, list<string>}>
     */
    public static function blocks(): iterable
    {
        [$a, $b, $c, $soft, $hard] = [new Text('a'), new Text('b'), new Text('c'), new SoftBreak(), new HardBreak()];
        $comment = static fn (string $value): Comment => new Comment(CommentForm::Line, $value);

        yield 'soft break in a strong' => [[[new Strong([$a, $soft, $b])], [$c]], "*a\nb*\nc", ['/0/0', '/0/0/1']];
        yield 'hard break in a strong' => [[[new Strong([$a, $hard, $b])], [$c]], "*a\nb*\nc", ['/0/0', '/0/0/1']];
        yield 'break in a strong in a link' => [
            [[new Link([new Text('k'), new Strong([$a, $soft, $b])], href: '/u')]],
            "[k{*a\nb*}](/u)",
            ['/0/0', '/0/0/1', '/0/0/1/1'],
        ];

        yield 'a hard break behind a blank reads back' => [[[new Strong([new Text('a '), $hard, $b])]], "*a \\\nb*", ['/0/0']];
        yield 'small caps have no mark' => [[[new SmallCaps([new Strong([$a, $soft, $b])])]], "*a\nb*", ['/0/0', '/0/0/0', '/0/0/0/1']];

        yield 'a comment escapes the strong behind it' => [[[$comment('x\\'), new Strong([$a])]], '%% x\\*a*', ['/0/0', '/0/1']];
        yield 'a comment escapes the code behind it' => [[[$comment('x\\'), new Code('a')]], '%% x\\`a`', ['/0/0', '/0/1']];
        yield 'an escaped backslash escapes nothing' => [[[$comment('x\\\\'), new Strong([$a])]], '%% x\\\\*a*', ['/0/0']];
        yield 'only the brace is escaped' => [[[$comment('x\\'), new Strong([$a]), $b]], '%% x\\{*a*}b', ['/0/0']];
        yield 'a comment escapes the closer' => [[[new Strong([$b, $comment('x\\')]), $c]], '{*b %% x\\*}c', ['/0/0', '/0/0/1']];
        yield 'a strong that ends in a comment reads back' => [
            [[new Text('a '), new Strong([$b, $comment('x')])]],
            'a {*b %% x*}',
            ['/0/1/1'],
        ];

        yield 'an empty text before a comment' => [[[new Text(''), $comment('x')]], '', ['/0/1']];
        yield 'a soft break before a comment' => [[[$a, $soft, $comment('x')]], 'a', ['/0/1', '/0/2']];
    }
}
