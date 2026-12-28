<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Extension\CommonMark\Node\Block\HtmlBlock;
use League\CommonMark\Util\RegexHelper;

/**
 * Tells which lines of a source, read in order, stand in a raw HTML block (CommonMark 4.6).
 *
 * @internal
 */
final class HtmlBlockLines
{
    /**
     * @var string
     */
    private const CONTAINERS = '/\A(?:[ \t]*(?:>|(?:[-+*]|[0-9]{1,9}[.)])(?=[ \t])))*[ \t]*/';

    /**
     * @var int<0, 7>
     */
    private int $type = 0;

    private bool $paragraph = false;

    public function holds(string $line): bool
    {
        $text = (string)preg_replace(self::CONTAINERS, '', $line);
        if ($this->type === 0) {
            $this->type = $text !== '' && $text[0] === '<' ? $this->opened($text) : 0;
            $this->paragraph = $text !== '';
            if ($this->type === 0) {
                return false;
            }
        }
        $closed = $this->type < HtmlBlock::TYPE_6_BLOCK_ELEMENT
            ? preg_match(RegexHelper::getHtmlBlockCloseRegex($this->type), $text) === 1
            : $text === '';
        if ($closed) {
            $this->type = 0;
            $this->paragraph = false;
        }

        return true;
    }

    /**
     * @return int<0, 7>
     */
    private function opened(string $text): int
    {
        for ($type = HtmlBlock::TYPE_1_CODE_CONTAINER; $type <= HtmlBlock::TYPE_7_MISC_ELEMENT; $type++) {
            if ($type === HtmlBlock::TYPE_7_MISC_ELEMENT && $this->paragraph) {
                break;
            }
            if (preg_match(RegexHelper::getHtmlBlockOpenRegex($type), $text) === 1) {
                return $type;
            }
        }

        return 0;
    }
}
