<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Cli;

use MarkupCarve\Carve\Cli\Command;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class JsonOptionTypes6539Test extends TestCase
{
    /**
     * @return array<string, array{list<string>}>
     */
    public static function invalidOptions(): array
    {
        return [
            'rules list' => [['lint', '--rules', '[]', '-']],
            'rules null' => [['lint', '--rules', 'null', '-']],
            'platforms object' => [['lint', '--platforms', '{}', '-']],
            'platforms numeric object' => [['lint', '--platforms', '{"0":"github"}', '-']],
            'platforms null' => [['lint', '--platforms', 'null', '-']],
            'labels list' => [['render', '--labels', '[]', '-']],
            'symbols list' => [['render', '--symbols', '[]', '-']],
            'url policy list' => [['render', '--url-policy', '[]', '-']],
            'url policy nested object' => [['render', '--url-policy', '{"deny":{}}', '-']],
            'social list' => [['render', '--social', '[]', '-']],
            'extensions object' => [['render', '--extensions', '{}', '-']],
            'extension options list' => [['render', '--extensions', '[]', '--extension-options', '[]', '-']],
            'named rules list' => [['lint', '--option', 'rules=[]', '-']],
            'named platforms object' => [['lint', '--option', 'platforms={}', '-']],
        ];
    }

    /**
     * @param list<string> $args
     */
    #[DataProvider('invalidOptions')]
    public function testWrongJsonRootTypeIsUsageError(array $args): void
    {
        [$status, $out, $err] = self::call($args);
        self::assertSame(2, $status);
        self::assertSame('', $out);
        self::assertStringStartsWith('carve[usage]: ', $err);
    }

    public function testValidEmptyJsonShapesRemainAccepted(): void
    {
        foreach ([['--rules', '{}'], ['--platforms', '[]']] as [$flag, $value]) {
            self::assertSame([0, '', ''], self::call(['lint', $flag, $value, '-']));
        }
        foreach ([['--labels', '{}'], ['--symbols', '{}'], ['--url-policy', '{}'], ['--social', 'null']] as [$flag, $value]) {
            self::assertSame([0, "<p>ok</p>\n", ''], self::call(['render', $flag, $value, '-']));
        }
    }

    /**
     * @param list<string> $args
     *
     * @return array{int, string, string}
     */
    private static function call(array $args): array
    {
        $in = fopen('php://memory', 'r+');
        $out = fopen('php://memory', 'r+');
        $err = fopen('php://memory', 'r+');
        self::assertIsResource($in);
        self::assertIsResource($out);
        self::assertIsResource($err);
        fwrite($in, "ok\n");
        rewind($in);
        $status = Command::main($args, $in, $out, $err);
        rewind($out);
        rewind($err);

        return [$status, (string)stream_get_contents($out), (string)stream_get_contents($err)];
    }
}
