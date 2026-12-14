<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-B-146, C2-W-117 (carve#7521): soft breaks that lead a supplied caption are left out and reported, so the content
 * stands on the caret line; a caption with nothing else is left out.
 */
final class CaptionLeadBreaks7521Test extends TestCase
{
    /**
     * @var array
     */
    private const HOSTS = [
        'quote' => "> x\n",
        'code' => "```\nx\n```\n",
        'table' => "|= a |\n| b |\n",
        'image' => "![x](i)\n",
    ];

    /**
     * @return array<string, array{string, string}>
     */
    public static function hosts(): array
    {
        $out = [];
        foreach (self::HOSTS as $name => $source) {
            $out[$name] = [$name, $source];
        }

        return $out;
    }

    #[DataProvider('hosts')]
    public function testLeadingSoftBreaksLeaveTheCaretLine(string $name, string $source): void
    {
        $written = self::write($source, [self::soft(), self::soft(), self::text('a')]);

        $this->assertSame($source . "^ a\n", $written[0], $name);
        $this->assertSame([
            ['structure-unspellable', '/children/0/caption/children/0/children/0'],
            ['structure-unspellable', '/children/0/caption/children/0/children/1'],
        ], $written[1], $name);
    }

    #[DataProvider('hosts')]
    public function testCaptionOfOnlyABreakWithAttributesIsLeftOut(string $name, string $source): void
    {
        $written = self::write($source, [['type' => 'soft_break', 'attrs' => ['id' => 'b']]]);

        $this->assertSame($source, $written[0], $name);
        $this->assertSame([
            ['structure-unspellable', '/children/0/caption'],
            ['structure-unspellable', '/children/0/caption/children/0/children/0'],
        ], $written[1], $name);
    }

    /**
     * The content after the dropped breaks takes the escapes it takes without them.
     *
     * @return array<string, array{array<array<string, mixed>>}>
     */
    public static function contents(): array
    {
        return [
            'strong-shaped text' => [[self::text('*a* b')]],
            'hash' => [[self::text('# x')]],
            'caret' => [[self::text('^ x')]],
            'emphasis' => [[['type' => 'emphasis', 'children' => [self::text('a')]]]],
            'later break' => [[self::text('a'), self::soft(), self::text('b')]],
            'no-break space' => [[['type' => 'non_breaking_space'], self::text('a')]],
            'hard break' => [[['type' => 'hard_break'], self::text('a')]],
        ];
    }

    /**
     * @param array<array<string, mixed>> $content
     */
    #[DataProvider('contents')]
    public function testContentIsWrittenAsWithoutTheBreak(array $content): void
    {
        [$expected, $losses] = self::write("> x\n", $content);
        $losses = array_map(static fn (array $loss): array => [
            $loss[0], preg_replace_callback(
                '~(/caption/children/0/children/)(\d+)~',
                static fn (array $m): string => $m[1] . ((int)$m[2] + 1),
                (string)$loss[1],
            ),
        ], $losses);
        array_unshift($losses, ['structure-unspellable', '/children/0/caption/children/0/children/0']);

        $this->assertSame([$expected, $losses], self::write("> x\n", [self::soft(), ...$content]));
    }

    /**
     * @param string $source
     * @param array<array<string, mixed>> $content
     *
     * @return array{string, array<array{string, string|null}>}
     */
    private static function write(string $source, array $content): array
    {
        $tree = json_decode(Carve::encodeTree(Carve::parse($source)), true);
        $tree['children'][0]['caption'] = ['type' => 'caption', 'children' => [['type' => 'paragraph', 'children' => $content]]];
        $written = Carve::writeWithDiagnostics(Opts::doc($tree));

        return [$written->source, array_map(static fn ($d): array => [$d->code->value, $d->path], $written->diagnostics)];
    }

    /**
     * @return array<string, string>
     */
    private static function soft(): array
    {
        return ['type' => 'soft_break'];
    }

    /**
     * @return array<string, string>
     */
    private static function text(string $value): array
    {
        return ['type' => 'text', 'value' => $value];
    }
}
