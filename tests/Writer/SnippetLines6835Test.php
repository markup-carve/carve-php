<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Enum\InlineExtensionForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\SnippetDefinition;
use MarkupCarve\Carve\Ast\Node\SoftBreak;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ClaimTransform;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-159, C2-W-124: each line break of a snippet value is a space, reported once at its own path. The definition is
 * reported only where its value writes nothing.
 */
final class SnippetLines6835Test extends TestCase
{
    /**
     * @return array<string, array{list<array<string, mixed>>, string, list<string>}>
     */
    public static function values(): array
    {
        $text = static fn (string $value): array => ['type' => 'text', 'value' => $value];
        $node = static fn (string $type, array ...$children): array => ['type' => $type, 'children' => $children];
        $ruby = static fn (array ...$base): array => [

            'type' => 'ruby',
            'pairs' => [
                ['type' => 'ruby_pair', 'base' => $base, 'annotation' => [$text('r')]],
            ],
        ];
        $soft = ['type' => 'soft_break'];
        $long = [$node('paragraph', $text('x'), $soft, $text('y'))];
        $hard = ['type' => 'hard_break'];
        $comment = ['type' => 'comment', 'form' => 'line', 'value' => 'x'];
        $space = ['type' => 'non_breaking_space'];

        return [
            'soft break' => [[$text('a'), $soft, $text('b')], '{$v}: a b', ['0/children/1']],
            'two kinds' => [[$text('a'), $hard, $text('b'), $soft, $text('c')], '{$v}: a b c', ['0/children/1', '0/children/3']],
            'soft break at the end' => [[$text('a'), $soft], '{$v}: a', ['0/children/1']],
            'hard break at the end' => [[$text('a'), $hard], '{$v}: a\\', []],
            'hard break before an empty text' => [[$text('a'), $hard, $text('')], '{$v}: a\\', ['0/children/2']],
            'blanks before a break' => [[$text('a '), $soft, $text('b')], '{$v}: a b', ['0/children/1']],
            'in strong' => [
                [$node('strong', $text('a'), $soft, $text('b'))], '{$v}: *a b*', ['0/children/0/children/1'],
            ],
            'in a ruby base' => [
                [$ruby($text('a'), $hard, $text('b'))], '{$v}: a b(r)', ['0/children/0', '0/children/0/pairs/0/base/1'],
            ],
            'at the end of small caps' => [
                [$node('small_caps', $text('a'), $hard)], '{$v}: a', ['0/children/0', '0/children/0/children/1'],
            ],
            'behind a line comment' => [[$text('a'), $comment, $hard], '{$v}: a %% x', ['0/children/2']],
            'behind a no-break space' => [[$text('a'), $space, $soft, $text('b')], '{$v}: a\\  b', ['0/children/2']],
            'nothing else' => [[$soft], '{$v}:', ['0', '0/children/0']],
            'nothing else in small caps' => [
                [$soft, $node('small_caps', $soft)],
                '{$v}:',
                ['0', '0/children/0', '0/children/1', '0/children/1/children/0'],
            ],
            'in a slot that is not written' => [
                [
                    ['type' => 'image', 'src' => 'u', 'alt' => 'a', 'longDescription' => $long],
                    $soft,
                    $text('b'),
                ],
                '{$v}: ![a](u) b',
                ['0/children/0/longDescription', '0/children/1'],
            ],
            'before a pair without content' => [
                [$soft, $node('strong')], '{$v}:', ['0', '0/children/0', '0/children/1'],
            ],
            'blanks of a text with a language' => [
                [$text('a ') + ['lang' => 'de'], $soft, $text('b')], '{$v}: a b', ['0/children/0/lang', '0/children/1'],
            ],
            'blank text with a language' => [
                [$text('a '), $text(' ') + ['lang' => 'de'], $soft, $text('b')],
                '{$v}: a b',
                ['0/children/1/lang', '0/children/2'],
            ],
            'line feed in a text' => [[$text("a\nb")], '{$v}: a b', ['0/children/0/value']],
            'line feed in the second text' => [[$text('a'), $text("b\nc")], '{$v}: ab c', ['0/children/1/value']],
        ];
    }

    /**
     * @param list<array<string, mixed>> $children
     * @param string $line
     * @param list<string> $lost The paths of the losses, below `/children/`.
     */
    #[DataProvider('values')]
    public function testEachBreakIsReportedAtItsPath(array $children, string $line, array $lost): void
    {
        $tree = Carve::decodeTree(json_encode([
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [
                ['type' => 'snippet_definition', 'name' => 'v', 'children' => $children],
                ['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => 'p']]],
            ],
        ], JSON_THROW_ON_ERROR));
        $before = serialize($tree);
        $written = Carve::writeWithDiagnostics($tree);

        self::assertSame($line . "\n\np\n", $written->source);
        self::assertSame(
            array_map(static fn (string $path): string => '/children/' . $path, $lost),
            array_map(static fn (Diagnostic $entry): ?string => $entry->path, $written->diagnostics),
        );
        self::assertSame($before, serialize($tree));
    }

    /**
     * C2-X-049: a source is compared with the node, so a fallback changes only where it is written.
     *
     * @param string $body
     * @param string $line
     * @param list<string> $lost
     */
    #[TestWith(['foo', '{$v}: q :box[foo] z', ['1']])]
    #[TestWith(['bar', '{$v}: q a b z', ['1', '2', '2/fallback/0/value']])]
    public function testAFallbackWithABreakKeepsItsSource(string $body, string $line, array $lost): void
    {
        $transform = new class implements ClaimTransform {
            public function transform(Claim $claim): ?Node
            {
                $core = $claim->typedNode();
                $isFoo = $core instanceof InlineExtension && Carve::plainText($core->children) === 'foo';

                return new InlineExtension(children: [], name: 'x.box', version: '1', fallback: $isFoo ? [new Text("a\nb")] : []);
            }
        };
        $box = new ExtensionDefinition(
            'x.box',
            '1',
            matcher: new Matcher(InlineExtensionForm::Inline, 'box'),
            transform: $transform,
        );
        $tree = Carve::decodeTree('{"type":"document","astVersion":"3.0",'
            . '"extensions":[{"name":"x.box","version":"1","required":false,"slots":[]}],"children":['
            . '{"type":"snippet_definition","name":"v","children":[{"type":"text","value":"q"},{"type":"soft_break"},'
            . '{"type":"inline_extension","name":"x.box","version":"1","children":[],"fallback":[{"type":"text","value":"a\\nb"}],'
            . '"source":{"form":"inline","name":"box","body":"' . $body . '"}},{"type":"text","value":" z"}]}]}');
        $written = Carve::writeWithDiagnostics($tree, new Options(extensions: [$box]));

        self::assertSame($line . "\n", $written->source);
        self::assertSame(
            array_map(static fn (string $path): string => '/children/0/children/' . $path, $lost),
            array_map(static fn (Diagnostic $entry): ?string => $entry->path, $written->diagnostics),
        );
    }

    public function testManyBlanksBeforeBreaksKeepTheirPaths(): void
    {
        $children = $lost = [];
        for ($at = 0; $at < 600; $at += 3) {
            array_push($children, new Text('a'), new Text(' '), new SoftBreak());
            $lost[] = '/children/0/children/' . ($at + 2);
        }
        $children[] = new Text('b');
        $written = Carve::writeWithDiagnostics(new Document([new SnippetDefinition('v', $children)]));

        self::assertSame('{$v}: ' . str_repeat('a ', 200) . "b\n", $written->source);
        self::assertSame($lost, array_map(static fn (Diagnostic $entry): ?string => $entry->path, $written->diagnostics));
    }
}
