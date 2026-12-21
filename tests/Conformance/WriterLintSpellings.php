<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Conformance;

/**
 * C2-W-146 (carve#8355). Only the backslashes at these byte offsets change in the pinned strings.
 * Remove the corrections when the spec pin carries the ruling.
 */
final class WriterLintSpellings
{
    /**
     * @var array<string, list<int>>
     */
    private const OFFSETS = [
        'CC-1662' => [9],
        'CC-2632' => [23],
        'CC-2745' => [21],
        'CC-3095' => [220],
        'CC-3105' => [0],
        'CC-3313' => [7],
        'CC-3441' => [52, 22],
        'CC-3502' => [7],
        'row-losses-data-carve-raw' => [4, 0],
        'sweep-35' => [21],
        'ticket-carve-7876-content-brace' => [52, 22],
        'test-html-f774f02cca' => [30],
        'cc-3244' => [1],
        'cc-3244-misnested' => [11],
        'cc-3245' => [5],
        'row-tags-noparse' => [5],
        'row-policy-stray-closer' => [12],
        'ticket-carve-7706-table' => [27],
        'ticket-carve-7706-row' => [7],
        'test-bbcode-0466127fc5' => [13],
        'test-bbcode-0723eaf938' => [2],
        'test-bbcode-1528277eb2' => [3],
        'test-bbcode-36197294cb' => [2],
        'test-bbcode-3b536c2abf' => [4],
        'test-bbcode-406f224cc1' => [13],
        'test-bbcode-9b1fe81157' => [20],
        'test-bbcode-bc3f37f208' => [2],
        'test-bbcode-bc40bf4c88' => [2],
        'test-bbcode-bf7e116a03' => [9],
        'test-bbcode-fa1ca777d6' => [20],
        'ticket-carve-js-6190' => [0],
        'ticket-carve-php-6503' => [17],
        'test-djot-053c691095' => [5],
        'test-djot-0a198013c1' => [5],
        'test-djot-0f6ca3eb6a' => [5],
        'test-djot-14f716a221' => [5],
        'test-djot-1c3ba474c5' => [5],
        'test-djot-1e8f06f0b1' => [5],
        'test-djot-3be5c297b1' => [2],
        'test-djot-3c63da94ab' => [5, 0],
        'test-djot-48282d0856' => [5],
        'test-djot-58e564f49d' => [5],
        'test-djot-5cd132fa1e' => [5],
        'test-djot-60a15ca3fa' => [5],
        'test-djot-63b68c0728' => [10],
        'test-djot-654703c69d' => [5],
        'test-djot-6fb19aee82' => [3],
        'test-djot-78ce58dd80' => [0],
        'test-djot-7c1742a16f' => [3],
        'test-djot-7ca12329e4' => [2],
        'test-djot-a0cee91076' => [6],
        'test-djot-ab9bd3e261' => [2],
        'test-djot-afac35b67c' => [5],
        'test-djot-bda091242e' => [73, 69],
        'test-djot-be73f45f53' => [0],
        'test-djot-c1ae2331a9' => [5],
        'test-djot-cac70403d6' => [5],
        'test-djot-ce0be89b4e' => [5],
        'test-djot-dfd740d9c4' => [5],
        'test-djot-e8b21299c4' => [14],
        'test-djot-f043e20491' => [6],
        'ticket-carve-php-6626' => [6],
        'shared-import-gfm-angle-autolink-template-7476' => [12],
        'test-gfm-037674cf64' => [4],
        'test-gfm-03ae25a03c' => [4],
        'test-gfm-06ee1e898a' => [7],
        'test-gfm-0d8604c21a' => [0],
        'test-gfm-261a04a0aa' => [5],
        'test-gfm-2d87979049' => [14],
        'test-gfm-31ca899e85' => [13],
        'test-gfm-4128bdc892' => [18],
        'test-gfm-4af873f101' => [0],
        'test-gfm-6cca711275' => [5, 0],
        'test-gfm-77574f9c94' => [5, 0],
        'test-gfm-7955a4d300' => [4, 0],
        'test-gfm-8db8231cc0' => [34, 22],
        'test-gfm-96a1848ddc' => [0],
        'test-gfm-9c46b9abbc' => [7],
        'test-gfm-ac1ad91f1f' => [6],
        'test-gfm-ac3d7045a8' => [4],
        'test-gfm-b61f4c82a7' => [5],
        'test-gfm-c8e03c8472' => [10],
        'test-gfm-ce950ec423' => [4, 0],
        'test-gfm-e742748ce1' => [13],
        'test-gfm-f18500f6c5' => [5],
        'test-gfm-f2fa2d0126' => [7],
        'sweep-gfm-568c925963' => [31],
        'sweep-gfm-5b08103d81' => [17],
        'ticket-carve-rs-5377' => [11],
        'shared-import-markdown-angle-autolink-template-7476' => [12],
        'test-commonmark-3896038f78' => [8],
        'test-commonmark-3ced2076f3' => [5],
        'test-commonmark-47697409d9' => [3016],
        'test-commonmark-7f9beff535' => [616],
        'test-commonmark-879172c835' => [21],
    ];

    public function corrected(string $id, string $source): string
    {
        foreach (self::OFFSETS[$id] ?? [] as $offset) {
            $source = substr_replace($source, '\\', $offset, 0);
        }

        return $source;
    }
}
