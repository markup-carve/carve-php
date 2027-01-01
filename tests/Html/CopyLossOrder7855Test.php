<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Html;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Cli\CliOptions;
use MarkupCarve\Carve\Cli\Command;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Engine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-H-205: the losses of a snippet copy stand behind those of the attributes of the node around its use, wherever the
 * definition stands.
 */
final class CopyLossOrder7855Test extends TestCase
{
    /**
     * @var string
     */
    private const DEFINITION = '{$v}: [b](javascript:b)' . "\n\n";

    /**
     * @return array<string, array{0: string, 1: list<string>, 2?: array<string, mixed>}>
     */
    public static function sources(): array
    {
        $copy = '/children/0/children/0/href';

        return [
            'heading' => [
                self::DEFINITION . "{data-marker=y}\n" . '= {{ $v }} [a](javascript:a)' . "\n",
                ['/children/1', $copy, '/children/1/children/2/href'],
            ],
            'definition behind the heading' => [
                "{data-marker=y}\n" . '= {{ $v }} [a](javascript:a)' . "\n\n" . self::DEFINITION,
                ['/children/0', '/children/1/children/0/href', '/children/0/children/2/href'],
            ],
            'strong' => [
                self::DEFINITION . '*{{ $v }} [a](javascript:a)*{data-marker=y}' . "\n",
                ['/children/1/children/0', $copy, '/children/1/children/0/children/2/href'],
            ],
            'list and item' => [
                self::DEFINITION . "{data-marker=y}\n" . '-{data-marker=z} {{ $v }}' . "\n- [a](javascript:a)\n",
                ['/children/1', '/children/1/children/0', $copy, '/children/1/children/1/children/0/children/0/href'],
            ],
            'captioned image' => [
                self::DEFINITION . "{data-marker=y}\n![a](javascript:i)\n" . '^ {{ $v }}' . "\n",
                ['/children/1', '/children/1/children/0/src', $copy],
            ],
            'title of an admonition' => [
                self::DEFINITION . "{data-marker=y}\n" . '::: note "{{ $v }}"' . "\n[a](javascript:a)\n:::\n",
                ['/children/1', $copy, '/children/1/children/0/children/0/href'],
            ],
            'table of contents before the heading' => [
                self::DEFINITION . "{data-marker=y}\n::: toc\n:::\n\n{data-marker=z}\n" . '= {{ $v }}' . "\n",
                ['/children/1', '/children/2', $copy],
            ],
            'comment held back in front of the host' => [
                self::DEFINITION . "> %% c\n>\n" . '> *{{ $v }}*{data-marker=y}' . "\n",
                ['/children/0', '/children/1/children/0', '/children/1/children/1/children/0', $copy],
                ['profile' => 'comment'],
            ],
            'comment held back, attributes written after the content' => [
                self::DEFINITION . "> %% c\n>\n> {data-marker=y}\n" . '> - {{ $v }}' . "\n",
                ['/children/0', '/children/1/children/0', '/children/1/children/1', $copy],
                ['profile' => 'comment'],
            ],
            'paragraph with a lost link in front of the use' => [
                self::DEFINITION . "{data-marker=y}\n" . '[a](javascript:a) {{ $v }}' . "\n",
                ['/children/1', '/children/1/children/0/href', $copy],
            ],
            'paragraph of a use alone, with the attributes of the definition' => [
                "{data-marker=y}\n" . self::DEFINITION . '{{ $v }}' . "\n",
                ['/children/1', $copy],
            ],
            'use alone in a container, with the attributes of the definition' => [
                "{data-marker=e}\n" . self::DEFINITION . "{data-marker=y}\n::: note\n" . '{{ $v }}' . "\n:::\n",
                ['/children/1', '/children/1/children/0', $copy],
            ],
            'comments around a use whose definition stands at the end' => [
                "> %% c\n>\n> " . '{{ $v }}' . "\n>\n> [k](javascript:k)\n>\n> %% d\n\n" . self::DEFINITION,
                [
                    '/children/0/children/0',
                    '/children/1/children/0/href',
                    '/children/0/children/2/children/0/href',
                    '/children/0/children/3',
                    '/children/1',
                ],
                ['profile' => 'comment'],
            ],
            'notes placed in front of the reference' => [
                "::: footnotes\n:::\n\n{data-marker=y}\n= y^[[b](javascript:b)]\n",
                ['/children/1/children/1/children/0/href', '/children/1'],
            ],
        ];
    }

    /**
     * @param string $source
     * @param list<string> $paths
     * @param array<string, mixed> $options
     */
    #[DataProvider('sources')]
    public function testTheHostStandsBeforeTheCopy(string $source, array $paths, array $options = []): void
    {
        foreach ([1, 2, 3, 100] as $limit) {
            $limited = ['maxLosses' => $limit] + $options;
            $kept = array_slice($paths, 0, $limit);
            $results = [
                'library' => Carve::renderWithDiagnostics($source, (new CliOptions($limited, CliOptions::RENDER))->options),
                'engine' => Engine::renderWithDiagnostics($source, $limited),
            ];
            foreach ($results as $name => $result) {
                $found = [];
                foreach ($result->diagnostics as $entry) {
                    if ($entry->channel === Channel::RenderLoss) {
                        $found[] = $entry->path;
                    }
                }
                self::assertSame($kept, $found, "$name, limit $limit");
                self::assertSame(count($paths) - count($kept), $result->suppressedDiagnostics, "$name, limit $limit");
            }
        }
    }

    public function testTheCommandKeepsTheLossOfTheHost(): void
    {
        [$in, $out, $err] = [fopen('php://memory', 'r+'), fopen('php://memory', 'r+'), fopen('php://memory', 'r+')];
        self::assertIsResource($in);
        self::assertIsResource($out);
        self::assertIsResource($err);
        fwrite($in, self::DEFINITION . "{data-marker=y}\n" . '= {{ $v }} [a](javascript:a)' . "\n");
        rewind($in);
        Command::main(['render', '--max-render-losses', '1', '-'], $in, $out, $err);
        rewind($err);
        $report = (string)stream_get_contents($err);
        self::assertStringContainsString('carrier-attribute-dropped', $report);
        self::assertStringNotContainsString('destination-denied', $report);
    }
}
