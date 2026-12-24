<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Support;

use Closure;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Json\TreeEquality;
use MarkupCarve\Carve\Options;

/**
 * How a written source compares with the `carve` a case states (C2-W-166; conformance/README.md, "Backslashes of a
 * repair"): byte for byte, except that text that needs a repair may take other backslashes.
 */
final readonly class WrittenSource
{
    /**
     * @var string
     */
    private const ESCAPE = '/\\\\(?=[!-\/:-@[-`{-~])/';

    /**
     * A comment line, a link destination, a quoted attribute value, a code span or a backtick run that nothing closes,
     * or an escape.
     *
     * @var string
     */
    private const KEPT_OR_ESCAPE = '/^[ \t>]*%%[^\n]*|\]\((?:\\\\[^\n]|[^\\\\)\n])*\)|="(?:\\\\[^\n]|[^\\\\"\n])*"'
        . '|(`++)(?:.*?[^`]\1(?!`))?|\\\\([!-\/:-@[-`{-~])/ms';

    /**
     * The start of a list item (C2-B-034, C2-B-036), after indentation and quote marks.
     *
     * @var string
     */
    private const ITEM = '^[ \t>]*(?:[-*.]|(?:\d{1,9}|[A-Za-z]|[ivxlcdm]{2,9}|[IVXLCDM]{2,9})[.)])(?:[ \t]|$)';

    /**
     * @param \Closure(string): bool $stable Whether `fmt` returns the source unchanged and reports no loss.
     * @param \Closure(string, string): bool $sameTree
     */
    public function __construct(private Closure $stable, private Closure $sameTree)
    {
    }

    /**
     * @param array<string, mixed> $options The options of the case, of which `fmt` and the parse take theirs.
     */
    public static function ofEngine(array $options = []): self
    {
        $reads = Opts::of(array_intersect_key($options, ['extensions' => true]));
        $writes = Opts::of(array_intersect_key($options, ['alignTables' => true, 'extensions' => true, 'normalize' => true]));

        return new self(
            static function (string $source) use ($writes): bool {
                $again = Carve::formatWithDiagnostics($source, $writes);

                return $again->source === $source && self::losses($again->diagnostics) === [];
            },
            static fn (string $a, string $b): bool => TreeEquality::equal(
                self::tree($a, $reads),
                self::tree($b, $reads),
            ),
        );
    }

    /**
     * The entries that say that a `fmt` or a `write` lost something (C2-W-134), without the parse warnings.
     *
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public static function losses(array $diagnostics): array
    {
        return array_values(array_filter($diagnostics, static fn (Diagnostic $entry): bool => self::isLoss($entry->code->value)));
    }

    public static function isLoss(string $code): bool
    {
        return in_array($code, ['field-unspellable', 'structure-unspellable', 'writer-refused'], true);
    }

    /**
     * @return array<string, mixed>
     */
    private static function tree(string $source, ?Options $options): array
    {
        return json_decode(Carve::encodeTree(Carve::parse($source, $options)), true, 4096, JSON_THROW_ON_ERROR);
    }

    /**
     * @param string $expected
     * @param string $written
     * @param bool $sameLosses The call reported exactly the losses the case states; otherwise only the same bytes conform.
     */
    public function conforms(string $expected, string $written, bool $sameLosses): bool
    {
        if ($written === $expected) {
            return true;
        }
        if (!$sameLosses || preg_replace(self::ESCAPE, '', $written) !== preg_replace(self::ESCAPE, '', $expected)) {
            return false;
        }
        if (!($this->sameTree)($written, $expected) || !($this->stable)($written)) {
            return false;
        }

        foreach (self::bareSources($expected, $written) as $bare) {
            if (($this->sameTree)($bare, $expected)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The expected source with each part bare in which `$written` differs, one at a time, and with all of them bare.
     *
     * @return array<string>
     */
    private static function bareSources(string $expected, string $written): array
    {
        $wanted = self::parts($expected);
        // The written source has the same lines, but another line of it may look like an item.
        $lines = preg_split('/(?<=\n)/', $written, flags: PREG_SPLIT_NO_EMPTY) ?: [];
        $out = [implode('', array_map(self::bareText(...), $wanted))];
        foreach ($wanted as $at => $text) {
            $length = count(preg_split('/(?<=\n)/', $text, flags: PREG_SPLIT_NO_EMPTY) ?: []);
            if ($text !== implode('', array_splice($lines, 0, $length))) {
                $out[] = implode('', array_replace($wanted, [$at => self::bareText($text)]));
            }
        }

        return array_unique($out);
    }

    /**
     * @return array<string> The runs of blank lines, also in a quote, and the lines between them split before each list item.
     */
    private static function parts(string $source): array
    {
        return preg_split('/((?:^[ \t>]*(?:\n|\z))+)|(?=' . self::ITEM . ')/m', $source, flags: PREG_SPLIT_DELIM_CAPTURE) ?: [$source];
    }

    /**
     * One part without the escapes of its text. A literal backslash, written as two, stays.
     */
    private static function bareText(string $text): string
    {
        return (string)preg_replace_callback(
            self::KEPT_OR_ESCAPE,
            static fn (array $match): string => isset($match[2]) && $match[2] !== '\\' ? $match[2] : $match[0],
            $text,
        );
    }
}
