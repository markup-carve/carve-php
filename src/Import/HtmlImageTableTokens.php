<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * Repairs PHP HTMLDocument's dropped image tokens in table insertion contexts.
 * Token boundaries keep attributes and comments opaque; a same-length spelling keeps source offsets stable.
 *
 * @internal
 */
final class HtmlImageTableTokens
{
    /**
     * @var array<string>
     */
    private const VOID_TAGS = [
        'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta',
        'param', 'source', 'track', 'wbr', 'image',
    ];

    /**
     * @var array<string>
     */
    private const RAW_TAGS = ['script', 'style', 'textarea', 'title', 'xmp', 'iframe', 'noembed', 'noframes'];

    /**
     * @var array<string>
     */
    private const FOREIGN_BREAKOUT_TAGS = [
        'b', 'big', 'blockquote', 'body', 'br', 'center', 'code', 'dd', 'div', 'dl',
        'dt', 'em', 'embed', 'h1', 'h2',
        'h3', 'h4', 'h5', 'h6', 'head', 'hr', 'i', 'img', 'li', 'listing',
        'menu', 'meta', 'nobr', 'ol', 'p', 'pre',
        'ruby', 's', 'small', 'span', 'strong', 'strike', 'sub', 'sup', 'table', 'tt',
        'u', 'ul', 'var',
    ];

    /**
     * @var list<string>
     */
    private array $stack = [];

    public function normalize(string $html): string
    {
        if (stripos($html, '<image') === false) {
            return $html;
        }

        $length = strlen($html);
        $offset = 0;
        while ($offset < $length) {
            $lt = strpos($html, '<', $offset);
            if ($lt === false) {
                break;
            }
            if (substr($html, $lt, 4) === '<!--') {
                $end = strpos($html, '-->', $lt + 4);
                $offset = $end === false ? $length : $end + 3;

                continue;
            }
            if (!preg_match('/\G<(\/?)([a-z][a-z0-9:-]*)(?:"[^"]*"|\'[^\']*\'|[^\'">])*?>/i', $html, $match, 0, $lt)) {
                $offset = $lt + 1;

                continue;
            }
            $tag = strtolower($match[2]);
            $end = $lt + strlen($match[0]);
            if ($match[1] === '/') {
                $this->close($tag);
            } else {
                $this->breakOutOfForeign($tag);
                if ($tag === 'image' && $this->inTable() && !$this->inForeign()) {
                    $html = substr_replace($html, '<img  ', $lt, 6);
                }
                $foreignTag = $this->inForeign() || $tag === 'svg' || $tag === 'math';
                if (!in_array($tag, self::VOID_TAGS, true) && !($foreignTag && str_ends_with($match[0], '/>'))) {
                    $this->stack[] = $tag;
                }
                if ($tag === 'plaintext' && !$this->inForeign()) {
                    break;
                }
                if (in_array($tag, self::RAW_TAGS, true) && !$this->inForeign()) {
                    $close = [];
                    $found = preg_match('/<\/' . $tag . '(?=[\s\/>])/i', $html, $close, PREG_OFFSET_CAPTURE, $end);
                    $offset = $found === 1 ? $close[0][1] : $length;

                    continue;
                }
            }
            $offset = $end;
        }

        return $html;
    }

    private function close(string $tag): void
    {
        for ($i = count($this->stack) - 1; $i >= 0; --$i) {
            if ($this->stack[$i] === $tag) {
                $this->stack = array_slice($this->stack, 0, $i);

                return;
            }
        }
    }

    private function inTable(): bool
    {
        return in_array('table', $this->stack, true);
    }

    private function inForeign(): bool
    {
        return in_array('svg', $this->stack, true) || in_array('math', $this->stack, true);
    }

    private function breakOutOfForeign(string $tag): void
    {
        if (!$this->inForeign() || !in_array($tag, self::FOREIGN_BREAKOUT_TAGS, true)) {
            return;
        }

        for ($i = count($this->stack) - 1; $i >= 0; --$i) {
            if ($this->stack[$i] === 'svg' || $this->stack[$i] === 'math') {
                $this->stack = array_slice($this->stack, 0, $i);

                return;
            }
        }
    }
}
