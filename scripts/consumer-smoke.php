<?php

declare(strict_types=1);

// Run by consumer-smoke.sh inside a scratch project: one call of every public entry of Carve.

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveEngine;
use MarkupCarve\Carve\CarveException;
use MarkupCarve\Carve\Extension\Tabs;
use MarkupCarve\Carve\Extension\TabsMode;
use MarkupCarve\Carve\Option\ImportFormat;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Option\PhpImport;
use MarkupCarve\Carve\Options;
use MarkupCarve\Carve\Import\ImportInputError;
use MarkupCarve\Carve\Include\FileResolver;
use MarkupCarve\Carve\Layout\LayoutReader;
use MarkupCarve\Carve\CarveOptionError;
use MarkupCarve\Carve\Output\OutputWriter;

require __DIR__ . '/vendor/autoload.php';

function check(bool $ok, string $what): void
{
    if (!$ok) {
        fwrite(STDERR, "FAIL $what\n");
        exit(1);
    }
    echo "ok $what\n";
}

$dir = sys_get_temp_dir() . '/carve-smoke-' . getmypid();
@mkdir($dir);
file_put_contents($dir . '/part.crv', "Part.\n");
$includes = new Options(includes: new Includes(FileResolver::forRoot($dir)->resolve(...)));

$tree = Carve::parse("# T\n\n{{ part.crv }}\n", $includes);
check($tree->type()->value === 'document', 'parse');
check(Carve::parseWithDiagnostics("{#a}\nx\n\n{#a}\ny\n")->codes() === ['duplicate-id'], 'parseWithDiagnostics');
$layout = Carve::parseWithLayout("- a\n");
check(Carve::write($layout->tree, null, (new LayoutReader())->fromJson((string)json_encode($layout->layout))) === "- a\n", 'parseWithLayout, LayoutReader, write with the sidecar');
check(str_contains(Carve::render($tree), '<p>Part.</p>'), 'render tree');
check(Carve::render("a\n") === '<p>a</p>', 'render source');
check(Carve::renderWithDiagnostics('{{ x.crv }}')->codes() === ['include-no-resolver', 'include-unresolved'], 'renderWithDiagnostics');
check(json_decode(Carve::encodeTree(Carve::parse("a\n")), true, 512, JSON_THROW_ON_ERROR)['type'] === 'document', 'encodeTree');
check(Carve::lint("{#a}\nx\n\n{#a}\ny\n")[0]->code->value === 'duplicate-id', 'lint');
check(Carve::includeDependencies($tree)[0]->read === true, 'includeDependencies');
check(Carve::format("a  \nb\n") === "a\nb\n", 'format');
check(Carve::formatWithDiagnostics("a\n")->diagnostics === [], 'formatWithDiagnostics');
check(Carve::write(Carve::parse("x\n")) === "x\n", 'write');
check(Carve::writeWithDiagnostics(Carve::parse("x\n"))->source === "x\n", 'writeWithDiagnostics');
check(Carve::importDocument('<p>Hi</p>')->source === "Hi\n", 'importDocument');
// The consumer installs no suggested importer library.
foreach (['markdown' => 'league/commonmark', 'gfm' => 'league/commonmark', 'djot' => 'php-collective/djot'] as $from => $package) {
    try {
        Carve::importDocument("# Hi\n", null, new PhpImport(ImportFormat::from($from)));
        check(false, "importDocument from $from without $package");
    } catch (ImportInputError $e) {
        check(str_contains($e->getMessage(), "composer require $package"), "importDocument from $from without $package");
    }
}
$decoded = Carve::decodeTree(Carve::encodeEnvelope(Carve::parse("a\n")));
check(
    Carve::encodeTree($decoded) === Carve::encodeTree(Carve::decodeTree(Carve::encodeTree($decoded))),
    'encodeTree, encodeEnvelope, decodeTree',
);
Carve::validateTree($decoded);
check(true, 'validateTree');
$typed = (new CarveEngine())->smartTypographyTree(Carve::decodeTree('{"type":"document","astVersion":"3.0","children":[{"type":"paragraph",'
    . '"children":[{"type":"text","value":"\\"a\\" -- b..."}]}]}'), 'de');
check(Carve::write($typed) === "„a“ – b…\n", 'smartTypographyTree');
$position = Carve::positionOf("\u{e4}\nb", 3);
check($position->line === 2 && $position->column === 1, 'positionOf');
$before = Carve::parse("a b\n");
$patch = Carve::diffTree($before, Carve::parse("a c\n"));
$after = Carve::applyPatch($before, $patch, Carve::treeFingerprint($before));
check(Carve::diffTree($after, Carve::parse("a c\n")) === [], 'diffTree, applyPatch, treeFingerprint');
check(str_starts_with(Carve::sourceFingerprint('abc'), 'sha256:ba7816bf'), 'sourceFingerprint');
check(Carve::headingId('A b') === 'A-b', 'headingId');
check(Carve::SPEC_VERSION === '0.2' && strlen(Carve::SPEC_COMMIT) === 40 && in_array(NodeType::Text, NodeType::INLINE, true), 'SPEC_VERSION, SPEC_COMMIT, NodeType::INLINE');
check(Carve::version() !== '', 'version');
$registry = Carve::writers()->register(new class implements OutputWriter {
    public function target(): string
    {
        return 'stub';
    }

    public function write(Document $tree, ?Options $options = null): string
    {
        return $tree->type()->value;
    }
});
check(Carve::writeTo('stub', $decoded, null, $registry) === 'document', 'writers, writeTo');
check(str_contains(
    Carve::render(
        ":::: tabs\n::: tab \"A\"\nx\n:::\n::::\n",
        new Options(extensions: [Tabs::bundle(TabsMode::Css)]),
    ),
    'type="radio"',
), 'extensions');
try {
    Carve::render('a', new Options(headingShift: -1));
    check(false, 'option error');
} catch (CarveException $e) {
    check($e instanceof CarveOptionError, 'option error');
}
