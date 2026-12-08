<?php

declare(strict_types=1);

/**
 * The backed enums of the closed string sets of the AST schema. Each name is pinned here, so a schema path change
 * never renames a public type; a new closed set fails the generator until it gets a name.
 */
final class ApiEnumGenerator
{
    public const NAMESPACE = 'MarkupCarve\\Carve\\Ast\\Enum';

    /**
     * Enum name by the owner the generator describes (class plus field), for fields whose name alone is ambiguous.
     *
     * @var array<string, string>
     */
    private const BY_OWNER = [
        'AdmonitionKind' => 'AdmonitionKind',
        'DirectiveKind' => 'DirectiveKind',
        'SmartPunctuationKind' => 'SmartPunctuationKind',
        'CommentForm' => 'CommentForm',
        'BlockExtensionSourceForm' => 'BlockExtensionForm',
        'InlineExtensionSourceForm' => 'InlineExtensionForm',
        'SnippetUseMode' => 'SnippetMode',
        'CitationMode' => 'CitationMode',
        'DocumentStagesItem' => 'DocumentStage',
    ];

    /**
     * Enum name by field name, for fields that mean the same wherever they occur.
     *
     * @var array<string, string>
     */
    private const BY_FIELD = [
        'dir' => 'Dir',
        'role' => 'ParagraphRole',
        'align' => 'TableAlign',
        'resolvedAlign' => 'TableAlign',
        'valign' => 'TableVerticalAlign',
        'resolvedValign' => 'TableVerticalAlign',
        'scope' => 'TableCellScope',
        'span' => 'TableCellSpan',
        'alignment' => 'StyleAlignment',
        'direction' => 'StyleDirection',
        'char' => 'BulletChar',
        'style' => 'OrderedStyle',
        'delimiter' => 'OrderedDelimiter',
        'spacing' => 'ListSpacing',
        'mark' => 'TaskMark',
        'targetKind' => 'TargetKind',
        'refForm' => 'RefForm',
        'namespace' => 'XrefNamespace',
        'display' => 'XrefDisplay',
        'tocTarget' => 'TocTarget',
        'placement' => 'RunningPlacement',
    ];

    /**
     * Case names of values that are punctuation or differ only in case.
     *
     * @var array<string, array<string, string>>
     */
    private const CASES = [
        'BulletChar' => ['-' => 'Hyphen', '*' => 'Asterisk'],
        'OrderedStyle' => ['1' => 'Decimal', 'a' => 'LowerAlpha', 'A' => 'UpperAlpha', 'i' => 'LowerRoman', 'I' => 'UpperRoman'],
        'OrderedDelimiter' => ['.' => 'Period', ')' => 'Parenthesis'],
        'TaskMark' => [
            ' ' => 'Space',
            'x' => 'X',
            '_' => 'Underscore',
            '-' => 'Hyphen',
            '/' => 'Slash',
            '!' => 'Exclamation',
            '>' => 'GreaterThan',
            '?' => 'Question',
        ],
    ];

    /** @var array<string, list<string>> Values of each emitted enum. */
    private array $enums = [];

    /**
     * The enum class of a closed string set, registered for emission.
     *
     * @param list<string> $values
     */
    public function type(array $values, string $owner, string $field): string
    {
        $name = self::BY_OWNER[$owner] ?? self::BY_FIELD[$field] ?? null;
        if ($name === null) {
            throw new RuntimeException("No pinned enum name for $owner ($field); add it to ApiEnumGenerator");
        }
        if (isset($this->enums[$name]) && $this->enums[$name] !== $values) {
            throw new RuntimeException("Enum $name has two value sets; pin a separate name for $owner");
        }
        $this->enums[$name] = $values;

        return '\\' . self::NAMESPACE . '\\' . $name;
    }

    /**
     * The PHP expression of one case, for generated code.
     */
    public function caseOf(string $class, string $value): string
    {
        $name = substr($class, strrpos($class, '\\') + 1);

        return $class . '::' . $this->caseName($name, $value);
    }

    /**
     * @param callable(string): string $header
     *
     * @return array<string, string> Code by path relative to the repository root.
     */
    public function emit(callable $header): array
    {
        $files = [];
        foreach ($this->enums as $name => $values) {
            $code = $header(self::NAMESPACE) . "/**\n * A closed value set of the pinned 0.2 AST schema; `value` is the JSON spelling.\n */\n"
                . "enum $name: string\n{\n";
            foreach ($values as $value) {
                $code .= '    case ' . $this->caseName($name, $value) . ' = ' . var_export($value, true) . ";\n";
            }
            $files["src/Ast/Enum/$name.php"] = $code . "}\n";
        }

        return $files;
    }

    private function caseName(string $enum, string $value): string
    {
        $case = self::CASES[$enum][$value] ?? str_replace(' ', '', ucwords(str_replace(['_', '-'], ' ', $value)));
        $case = ucfirst($case);
        if (preg_match('/^[A-Z][A-Za-z0-9]*$/', $case) !== 1) {
            throw new RuntimeException("No case name for '$value' of $enum");
        }

        return $case;
    }
}
