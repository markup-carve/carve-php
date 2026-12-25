<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\NullableType;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassConst;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Property;
use PhpParser\Node\Stmt\Static_ as StaticVariables;
use PhpParser\Node\UnionType;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use SplFileInfo;

final class TypeRatchet
{
    /**
     * @var array<string, list<string>>
     */
    private const METRICS = [
        'source' => [
            'mixed', 'undocumented_array', 'static_methods', 'static_properties', 'kind_compares', 'files_over_800_lines',
        ],
        'public' => ['mixed', 'undocumented_array', 'static_methods', 'static_properties'],
    ];

    /**
     * @var int
     */
    private const MAX_FILE_LINES = 800;

    /**
     * @var array<string, array<string, int>>
     */
    private array $counts = [];

    /**
     * @var array<string, \PhpParser\Node\Expr>
     */
    private array $constantValues = [];

    /**
     * @var array<string, bool|null>
     */
    private array $constantCache = [];

    private ?string $currentClassName = null;

    private ?string $currentParentName = null;

    /**
     * @var array<string, true>
     */
    private array $publicTraits = [];

    public function __construct()
    {
        foreach (self::METRICS as $scope => $metrics) {
            $this->counts[$scope] = array_fill_keys($metrics, 0);
        }
    }

    /**
     * @throws \RuntimeException
     *
     * @return array<string, array<string, int>>
     */
    public function count(string $directory): array
    {
        foreach (PublicSurface::classNames() as $className) {
            foreach ((new ReflectionClass($className))->getTraitNames() as $traitName) {
                $this->publicTraits[$traitName] = true;
            }
        }
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $finder = new NodeFinder();
        $kinds = new KindCompareCounter();
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory));
        foreach ($files as $file) {
            if (!$file instanceof SplFileInfo || !$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $source = (string)file_get_contents($file->getPathname());
            $this->countMixedTokens($source);
            $lines = substr_count($source, "\n") + ($source !== '' && !str_ends_with($source, "\n") ? 1 : 0);
            if ($lines > self::MAX_FILE_LINES) {
                $this->counts['source']['files_over_800_lines']++;
            }
            $nodes = $parser->parse($source);
            if ($nodes === null) {
                throw new RuntimeException('Could not parse ' . $file->getPathname());
            }
            $nodes = (new NodeTraverser(new NameResolver()))->traverse($nodes);
            $this->countDeclarations($finder, $nodes);
            $this->counts['source']['kind_compares'] += $kinds->count($finder, $nodes);
            foreach ($finder->findInstanceOf($nodes, StaticVariables::class) as $static) {
                $this->counts['source']['static_properties'] += count($static->vars);
            }
        }

        return $this->counts;
    }

    /**
     * The counts that differ from the baseline through the change itself. A difference is inherited when the base has
     * the same count and the same recorded value.
     *
     * @param array<string, array<string, int>> $counts
     * @param array<string, array<string, int>> $baseline
     * @param array<string, array<string, int>>|null $baseBaseline
     * @param array<string, array<string, int>>|null $baseCounts
     *
     * @return list<string>
     */
    public function ownDifferences(array $counts, array $baseline, ?array $baseBaseline, ?array $baseCounts): array
    {
        $own = [];
        foreach ($counts as $scope => $metrics) {
            foreach ($metrics as $metric => $count) {
                $recorded = $baseline[$scope][$metric] ?? null;
                $inherited = $baseBaseline !== null && $baseCounts !== null
                    && $count === ($baseCounts[$scope][$metric] ?? null)
                    && $recorded === ($baseBaseline[$scope][$metric] ?? null);
                if ($count !== $recorded && !$inherited) {
                    $own[] = "$scope.$metric";
                }
            }
        }

        return $own;
    }

    private function countMixedTokens(string $source): void
    {
        foreach (token_get_all($source) as $token) {
            if (!is_array($token)) {
                continue;
            }
            if ($token[0] === T_STRING && strtolower($token[1]) === 'mixed') {
                $this->counts['source']['mixed']++;
            } elseif ($token[0] === T_DOC_COMMENT) {
                $this->counts['source']['mixed'] += preg_match_all('~\bmixed\b~i', $token[1]);
            }
        }
    }

    /**
     * @param \PhpParser\NodeFinder $finder
     * @param array<\PhpParser\Node> $nodes
     */
    private function countDeclarations(NodeFinder $finder, array $nodes): void
    {
        $publicMembers = [];
        foreach ($finder->findInstanceOf($nodes, ClassLike::class) as $class) {
            $name = $class->name === null || $class->namespacedName === null
                ? null : $class->namespacedName->toString();
            $isPublicClass = $name !== null
                && (isset(PublicSurface::CLASSES[$name]) || isset($this->publicTraits[$name]));
            $this->currentClassName = $name;
            $this->currentParentName = $class instanceof Class_ ? $class->extends?->toString() : null;
            $this->constantValues = [];
            $this->constantCache = [];
            foreach ($class->getConstants() as $constant) {
                foreach ($constant->consts as $value) {
                    $this->constantValues[$value->name->toString()] = $value->value;
                }
            }
            foreach ($class->getMethods() as $method) {
                if ($method->isStatic()) {
                    $this->counts['source']['static_methods']++;
                }
                if ($isPublicClass && $method->isPublic()) {
                    $publicMembers[spl_object_id($method)] = true;
                    $this->countPublicMethod($method);
                } elseif ($isPublicClass && strtolower($method->name->toString()) === '__construct') {
                    $this->countPromotedPublicParams($method);
                }
            }
            foreach ($class->getProperties() as $property) {
                $this->countProperty($property, $isPublicClass && $property->isPublic());
            }
            foreach ($class->getConstants() as $constant) {
                $this->countConstant($constant, $isPublicClass && $constant->isPublic());
            }
        }
        foreach ($finder->findInstanceOf($nodes, FunctionLike::class) as $function) {
            $this->countFunctionArrays($function, isset($publicMembers[spl_object_id($function)]));
        }
    }

    private function countPublicMethod(ClassMethod $method): void
    {
        if ($method->isStatic()) {
            $this->counts['public']['static_methods']++;
        }
        $this->counts['public']['mixed'] += $this->mixedInDoc($method->getDocComment()?->getText());
        $this->counts['public']['mixed'] += $this->mixedInType($method->getReturnType());
        foreach ($method->getParams() as $param) {
            $this->counts['public']['mixed'] += $this->mixedInType($param->type);
        }
    }

    private function countPromotedPublicParams(ClassMethod $method): void
    {
        $doc = $method->getDocComment()?->getText();
        foreach ($method->getParams() as $param) {
            if (!$param->isPromoted() || !$param->isPublic()) {
                continue;
            }
            $name = $param->var instanceof Variable && is_string($param->var->name) ? $param->var->name : '';
            $this->counts['public']['mixed'] += $this->mixedInType($param->type)
                + $this->mixedInDoc($this->annotationType($doc, 'param', $name));
            if ($this->hasArray($param->type) && !$this->documented($doc, 'param', $name)) {
                $this->counts['public']['undocumented_array']++;
            }
        }
    }

    private function countProperty(Property $property, bool $public): void
    {
        if ($property->isStatic()) {
            $this->counts['source']['static_properties'] += count($property->props);
            if ($public) {
                $this->counts['public']['static_properties'] += count($property->props);
            }
        }
        $doc = $property->getDocComment()?->getText();
        $undocumented = $this->hasArray($property->type) && !$this->documented($doc, 'var');
        if ($undocumented) {
            $this->counts['source']['undocumented_array']++;
            if ($public) {
                $this->counts['public']['undocumented_array']++;
            }
        }
        if ($public) {
            $this->counts['public']['mixed'] += $this->mixedInDoc($doc) + $this->mixedInType($property->type);
        }
    }

    private function countConstant(ClassConst $constant, bool $public): void
    {
        $doc = $constant->getDocComment()?->getText();
        if ($public) {
            $this->counts['public']['mixed'] += $this->mixedInDoc($doc) + $this->mixedInType($constant->type);
        }
        if ($this->documented($doc, 'var')) {
            return;
        }
        foreach ($constant->consts as $value) {
            if ($this->isArrayConstant($value->name->toString())) {
                $this->addUndocumented($public);
            }
        }
    }

    private function isArrayConstant(string $name): bool
    {
        if (array_key_exists($name, $this->constantCache)) {
            return $this->constantCache[$name] ?? false;
        }
        $this->constantCache[$name] = null;
        $value = $this->constantValues[$name] ?? null;
        $array = ($value !== null && $this->isArrayExpression($value))
            || $this->arrayValueFromClass($this->currentClassName ?? $this->currentParentName, $name);
        $this->constantCache[$name] = $array;

        return $array;
    }

    private function isArrayExpression(Expr $expression): bool
    {
        if ($expression instanceof Array_) {
            return true;
        }
        if ($expression instanceof Ternary) {
            $trueBranch = $expression->if ?? $expression->cond;
            if ($expression->cond instanceof ConstFetch) {
                $condition = strtolower($expression->cond->name->toString());
                if ($condition === 'true') {
                    return $this->isArrayExpression($trueBranch);
                }
                if ($condition === 'false') {
                    return $this->isArrayExpression($expression->else);
                }
            }

            return $this->isArrayExpression($trueBranch) && $this->isArrayExpression($expression->else);
        }
        if (
            !$expression instanceof ClassConstFetch || !$expression->class instanceof Name
            || !$expression->name instanceof Identifier
        ) {
            return false;
        }
        $className = $expression->class->toString();
        if (
            in_array(strtolower($className), ['self', 'static'], true)
            || ($this->currentClassName !== null && strcasecmp($className, $this->currentClassName) === 0)
        ) {
            return $this->isArrayConstant($expression->name->toString());
        }
        if (strtolower($className) === 'parent') {
            $className = $this->currentParentName ?? '';
        }

        return $this->arrayValueFromClass($className, $expression->name->toString());
    }

    private function arrayValueFromClass(?string $className, string $constantName): bool
    {
        if (
            $className === null || $className === '' || (!class_exists($className) && !interface_exists($className)
            && !trait_exists($className) && !enum_exists($className))
        ) {
            return false;
        }
        $constant = (new ReflectionClass($className))->getReflectionConstant($constantName);

        return $constant !== false && is_array($constant->getValue());
    }

    private function countFunctionArrays(FunctionLike $function, bool $public): void
    {
        $doc = $function->getDocComment()?->getText();
        if ($this->hasArray($function->getReturnType()) && !$this->documented($doc, 'return')) {
            $this->addUndocumented($public);
        }
        foreach ($function->getParams() as $param) {
            if (!$this->hasArray($param->type)) {
                continue;
            }
            $name = $param->var instanceof Variable && is_string($param->var->name) ? $param->var->name : '';
            if (!$this->documented($doc, 'param', $name)) {
                $this->addUndocumented($public);
            }
        }
    }

    private function addUndocumented(bool $public): void
    {
        $this->counts['source']['undocumented_array']++;
        if ($public) {
            $this->counts['public']['undocumented_array']++;
        }
    }

    private function documented(?string $doc, string $tag, string $parameter = ''): bool
    {
        $type = $this->annotationType($doc, $tag, $parameter);

        return $type !== null && preg_match('~(?:\b(?:array|list|non-empty-array|non-empty-list)\s*[<{]|\[\])~', $type) === 1;
    }

    private function annotationType(?string $doc, string $tag, string $parameter = ''): ?string
    {
        if ($doc === null) {
            return null;
        }
        $suffix = $parameter === '' ? '(?:\s|$)' : '\s+\$' . preg_quote($parameter, '~') . '(?:\s|$)';
        $pattern = $parameter === '' ? '([^\r\n*]+?)' : '([^\r\n]*?)';
        if (preg_match('~@' . $tag . '\s+' . $pattern . $suffix . '~', $doc, $match) !== 1) {
            return null;
        }

        return $match[1];
    }

    private function hasArray(?Node $type): bool
    {
        if ($type instanceof Identifier) {
            return strtolower($type->name) === 'array';
        }
        if ($type instanceof NullableType) {
            return $this->hasArray($type->type);
        }
        if ($type instanceof UnionType) {
            foreach ($type->types as $part) {
                if ($this->hasArray($part)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function mixedInType(?Node $type): int
    {
        if ($type instanceof Identifier) {
            return strtolower($type->name) === 'mixed' ? 1 : 0;
        }
        if ($type instanceof NullableType) {
            return $this->mixedInType($type->type);
        }
        if ($type instanceof UnionType) {
            return array_sum(array_map($this->mixedInType(...), $type->types));
        }

        return 0;
    }

    private function mixedInDoc(?string $doc): int
    {
        if ($doc === null) {
            return 0;
        }
        $count = preg_match_all('~\bmixed\b~i', $doc);
        if ($count === false) {
            throw new RuntimeException('Could not count mixed annotations');
        }

        return $count;
    }

    /**
     * Rises a maintainer accepted by name in `type-ratchet-allowances.json`: each listed public static method counts
     * once, and only while `$baseRef` lacks it, so the allowance lapses once the base carries the method.
     *
     * @throws \RuntimeException
     *
     * @return array<string, int>
     */
    public function allowedRises(string $root, string $baseRef): array
    {
        $path = $root . '/tests/PublicApi/type-ratchet-allowances.json';
        if (!is_file($path)) {
            return [];
        }
        $decoded = json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $allowed = [];
        foreach (['public.static_methods'] as $scope) {
            $methods = is_array($decoded) ? ($decoded[$scope] ?? []) : [];
            if (!is_array($methods)) {
                throw new RuntimeException('Invalid type ratchet allowances');
            }
            $rise = 0;
            foreach (array_keys($methods) as $name) {
                if ($this->newAllowedStatic($root, (string)$name, $baseRef, true)) {
                    $rise++;
                }
            }
            $allowed[$scope] = $rise;
        }

        return $allowed;
    }

    /**
     * @throws \RuntimeException
     */
    private function newAllowedStatic(string $root, string $name, string $baseRef, bool $public): bool
    {
        [$className, $method] = explode('::', $name, 2) + ['', ''];
        if (!class_exists($className) || !method_exists($className, $method)) {
            throw new RuntimeException("Type ratchet allowance names a missing method: $name");
        }
        $reflection = new ReflectionMethod($className, $method);
        $file = $reflection->getFileName();
        if (($public && !$reflection->isPublic()) || !$reflection->isStatic() || $file === false) {
            throw new RuntimeException("Type ratchet allowance is not an eligible static method: $name");
        }
        $relative = substr($file, strlen($root) + 1);
        $base = (string)shell_exec('git -C ' . escapeshellarg($root) . ' show ' . escapeshellarg("$baseRef:$relative") . ' 2>/dev/null');

        return preg_match('~\bstatic\s+function\s+' . preg_quote($method, '~') . '\s*\(~', $base) !== 1;
    }

    /**
     * A partial read accepts a baseline that predates a metric, as the base branch's baseline does once.
     *
     * @throws \RuntimeException
     *
     * @return array<string, array<string, int>>
     */
    public function decodeCounts(string $json, bool $partial = false): array
    {
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new RuntimeException('Invalid type ratchet baseline');
        }
        $counts = [];
        foreach (self::METRICS as $scope => $metrics) {
            if (!isset($decoded[$scope]) || !is_array($decoded[$scope])) {
                throw new RuntimeException("Missing $scope type ratchet counts");
            }
            foreach ($metrics as $metric) {
                $count = $decoded[$scope][$metric] ?? null;
                if ($partial && $count === null) {
                    continue;
                }
                if (!is_int($count) || $count < 0) {
                    throw new RuntimeException("Invalid $scope.$metric type ratchet count");
                }
                $counts[$scope][$metric] = $count;
            }
        }

        return $counts;
    }

    /**
     * @param array<string, array<string, int>> $counts
     */
    public function renderCounts(array $counts): string
    {
        return json_encode($counts, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    }

    /**
     * @throws \RuntimeException
     *
     * @return array<string, int>
     */
    public function phpstanBaselineEntries(string $text): array
    {
        if (preg_match('~^[ \t]+-[ \t]*\S~m', $text) === 1) {
            throw new RuntimeException('PHPStan baseline entries must have a count');
        }
        $entries = preg_split('~^[ \t]+-[ \t]*$~m', $text);
        if ($entries === false) {
            throw new RuntimeException('Could not read PHPStan baseline entries');
        }
        if (count($entries) === 1) {
            if (trim($text) === "parameters:\n\tignoreErrors: []") {
                return [];
            }

            throw new RuntimeException('PHPStan baseline has no counted entries');
        }
        if (trim($entries[0]) !== "parameters:\n\tignoreErrors:") {
            throw new RuntimeException('Unexpected PHPStan baseline header');
        }
        $result = [];
        foreach (array_slice($entries, 1) as $entry) {
            $fields = [];
            foreach (array_filter(array_map('trim', explode("\n", $entry))) as $line) {
                $pair = explode(': ', $line, 2);
                if (count($pair) !== 2 || isset($fields[$pair[0]])) {
                    throw new RuntimeException('Invalid PHPStan baseline entry');
                }
                $fields[$pair[0]] = $pair[1];
            }
            if (
                count($fields) !== 4 || !isset($fields['message'], $fields['identifier'], $fields['count'], $fields['path'])
                || !ctype_digit($fields['count']) || (int)$fields['count'] < 1
            ) {
                throw new RuntimeException('Each PHPStan baseline entry needs a message, identifier, path, and positive count');
            }
            $key = $fields['message'] . "\0" . $fields['identifier'] . "\0" . $fields['path'];
            $result[$key] = ($result[$key] ?? 0) + (int)$fields['count'];
        }

        return $result;
    }

    public function phpstanBaselineCount(string $text): int
    {
        return array_sum($this->phpstanBaselineEntries($text));
    }
}
