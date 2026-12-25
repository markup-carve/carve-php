<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Json;

use JsonException;
use MarkupCarve\Carve\Json\DeepJson;
use PHPUnit\Framework\TestCase;

/**
 * carve-php#7842: `json_decode()` stops at about 1,660 nested nodes whatever depth it is given.
 */
final class DeepJsonTest extends TestCase
{
    /**
     * Members before and after the deep one, of objects and lists.
     *
     * @var array
     */
    private const LEVELS = [
        ['{"b":[1.0,{"0":"}"}],"a":', '}'],
        ['[', ',"]\\"[",{}]'],
        ['{"7":null,"a":', ',"\\u0061b":-0.5}'],
        ['[[],2,', ']'],
        ['{"a":', '}'],
    ];

    public function testReadsPastTheCeilingOfJsonDecode(): void
    {
        foreach ([true, false] as $associative) {
            $json = str_repeat('{"children":[', 6000) . '"x"' . str_repeat(']}', 6000);
            $value = DeepJson::decode($json, $associative);
            self::assertSame($json, json_encode($value, 0, DeepJson::DEPTH));
        }
    }

    public function testReadsWhatJsonDecodeReadsAroundTheDeepMembers(): void
    {
        $before = implode('', array_column(self::LEVELS, 0));
        $after = implode('', array_reverse(array_column(self::LEVELS, 1)));
        $inner = str_repeat($before, 250) . '1' . str_repeat($after, 250);
        foreach ([true, false] as $associative) {
            $expected = json_encode(json_decode($inner, $associative, DeepJson::DEPTH, JSON_THROW_ON_ERROR), 0, DeepJson::DEPTH);
            self::assertIsString($expected);
            // The last of a repeated key wins, so the second deep member is replaced.
            $around = str_repeat('[', 4500);
            $json = $around . $inner . ',{"a":' . $inner . ',"a":2},' . $inner . str_repeat(']', 4500);
            $read = json_encode(DeepJson::decode($json, $associative), 0, DeepJson::DEPTH);
            self::assertSame($around . $expected . ',{"a":2},' . $expected . str_repeat(']', 4500), $read);
        }
    }

    public function testRefusesDamagedAndTooDeepText(): void
    {
        $deep = str_repeat('[', 6000) . '1' . str_repeat(']', 6000);
        $damaged = ['', '[', $deep . ']', '[' . $deep, $deep . ' x', '{' . $deep . " \n:1}", str_replace('1', '1,', $deep)];
        foreach ($damaged as $json) {
            self::assertSame(JSON_ERROR_SYNTAX, self::refusal($json), substr($json, -10));
        }
        self::assertSame(JSON_ERROR_CTRL_CHAR, self::refusal($deep . '"'));
        self::assertSame(JSON_ERROR_STATE_MISMATCH, self::refusal(substr($deep, 0, -1) . '}'));
        self::assertSame(JSON_ERROR_DEPTH, self::refusal(str_repeat('[', DeepJson::DEPTH + 1) . str_repeat(']', DeepJson::DEPTH + 1)));
        self::assertNull(self::refusal(str_repeat('[', DeepJson::DEPTH) . str_repeat(']', DeepJson::DEPTH)));
    }

    private static function refusal(string $json): ?int
    {
        try {
            DeepJson::decode($json);
        } catch (JsonException $e) {
            return $e->getCode();
        }

        return null;
    }
}
