<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\Diagnostics\ByteRange;
use MarkupCarve\Carve\EngineOptions as Options;
use MarkupCarve\Carve\Generated\Tables;

/**
 * The name and value tests the attribute writer applies to authored attributes (C2-H-116, C2-H-161, C2-H-162).
 *
 * @internal
 */
final class AttrValuePolicy
{
    /**
     * The value verdicts of `verdict()`: written, blanked, or blanked as a denied destination.
     *
     * @var int
     */
    public const KEPT = 0;

    /**
     * @var int
     */
    public const BLANKED = 1;

    /**
     * @var int
     */
    public const DENIED = 2;

    /**
     * C2-X-085: the URL sinks besides `url_list_attributes`.
     *
     * @var array<string, true>
     */
    private const URL_SINKS = [
        'href' => true,
        'xlink:href' => true,
        'src' => true,
        'action' => true,
        'poster' => true,
        'cite' => true,
    ];

    /**
     * Whether the writer blanks an authored value: under the URL policy of `$o`, or without one only by the default tests.
     *
     * @param string $lower
     * @param string $value
     * @param \MarkupCarve\Carve\EngineOptions|null $o
     *
     * @return bool
     */
    public function blanksValue(string $lower, string $value, ?Options $o = null): bool
    {
        return $this->verdict($lower, $value, $o) !== self::KEPT;
    }

    /**
     * C2-H-161, C2-H-116: an authored name the writer never writes, whatever its value.
     *
     * @param string $lower
     *
     * @return bool
     */
    public function omitsName(string $lower): bool
    {
        return $this->blockedName($lower) || isset(AttrWriter::RESERVED[$lower]);
    }

    public function blockedName(string $lower): bool
    {
        if (in_array($lower, Tables::URL_DROPPED_ATTRIBUTES['name'], true)) {
            return true;
        }
        foreach (Tables::URL_DROPPED_ATTRIBUTES['prefix'] as $prefix) {
            if (str_starts_with($lower, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * C2-X-085: whether an attribute of an extension's output is a URL sink.
     */
    public function isExtensionSink(string $lower): bool
    {
        return isset(self::URL_SINKS[$lower]) || isset(Tables::URL_LIST_ATTRIBUTES[$lower]);
    }

    /**
     * C2-H-160: whether the URL policy denies the destination, or a token of a URL list.
     */
    public function deniesDestination(string $lower, string $value, Options $o): bool
    {
        $list = Tables::URL_LIST_ATTRIBUTES[$lower] ?? null;
        $tokens = $list === null ? [$value] : preg_split($list ? '/[\s,]+/' : '/\s+/', $value, -1, PREG_SPLIT_NO_EMPTY);
        foreach ($tokens ?: [] as $token) {
            if (!UrlPolicy::passes($token, $o)) {
                return true;
            }
        }

        return false;
    }

    public function verdict(string $lower, string $value, ?Options $o, ?ByteRange &$denied = null): int
    {
        if (UrlPolicy::authoredValueFails($value)) {
            return self::BLANKED;
        }
        if (isset(Tables::URL_LIST_ATTRIBUTES[$lower])) {
            $sep = Tables::URL_LIST_ATTRIBUTES[$lower] ? '/[ \t\n\f\r,]+/' : '/[ \t\n\f\r]+/';
            // C2-H-161: one character class run, linear; authored URL list values only.
            foreach (preg_split($sep, $value, -1, PREG_SPLIT_NO_EMPTY | PREG_SPLIT_OFFSET_CAPTURE) ?: [] as [$token, $offset]) {
                if (UrlPolicy::authoredValueFails($token)) {
                    return self::BLANKED;
                }
                if ($o !== null && !UrlPolicy::passes($token, $o)) {
                    $denied = new ByteRange($offset, $offset + strlen($token));

                    return self::DENIED;
                }
            }
        }

        return $lower === 'style' && AttrWriter::styleFails($value) ? self::BLANKED : self::KEPT;
    }
}
