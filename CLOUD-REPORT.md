# Shared generated cases, part 2 (comments 81 to 157)

Base: `origin/main` at `dc1549270`. Branch: `cloud/b13-php-shared2`. PHP 8.3.6. Spec checkout: `1699cd0`; the pin of this repository is release 0.2.4.
Only the PHP part was worked on. `structure` and `field` below stand for `structure-unspellable` and `field-unspellable`.

## What changed

One line per fix. Each line is also the proposed changelog line. `CHANGELOG.md` is untouched.

| Comment | Commit | Changelog line | Clause |
|---|---|---|---|
| 84 | 904380bd2 | Markdown export: a list table inside a cell is written as its text with `carve.listTable` too. | expected output of the comment |
| 85 | b74bca87e | Markdown export: the note definitions of a list table follow the order of their numbers with and without the extension. | expected output of the comment |
| 155.2 | f7b581cd2 | Markdown export: a line block in a table cell breaks its lines with `<br>`. | expected output of the comment |
| 87 | b8bc12892 | An unresolved snippet in a claimed extension is reported once. | expected output of the comment |
| 102 | b9dcdad18 | Markdown and ANSI export: a refused autolink under the `comment` profile is its text. | C2-H-163 |
| 155.1 | bbb5fd6aa | Djot import: the attributes of a raw block are kept. | expected output of the comment |
| 155.5 | 32ac36e1c | HTML import: no space stays in front of a backlink in the middle of a note. | C2-M-063 |
| 155.4 | dfa33fe49 | HTML import: notes are placed in front of text that stands in a later footnote section. | C2-M-064 |
| 155.3 | ae92f6b35 | GFM import: an escaped dot no longer ends an email address. | cmark-gfm, as the comment states |
| 117, 128 | cb031c9b6 | Writer: a lost break is reported once; the report covers its fields. | C2-W-124, CC-9433 |
| 139 | 61db40d31 | Writer: every lost field of a break is reported, not only the first. | C2-W-117 |
| 82 | b17aed21f | Diff: raw HTML with `</caption>` in a table caption no longer repeats the text behind it. | C2-H-221 |
| 112 | 4b67e2ae3 | Writer: an emphasis or a strong around a comment that holds `%}` is written with braces. | C2-W-069, C2-I-025, C2-I-047 |
| 108, 144 | 8348fbe6b, fbd74b0b5 | Writer: an empty text at the end of a paragraph or between breaks is a loss of its own and no longer costs the node beside it. | C2-W-088, C2-W-124, CC-9539 |
| 132 | 0876cc5c0 | Writer: a lost break at the start of a paragraph leaves no blank line. | C2-W-002, C2-W-117, CC-9502 |
| 147 | dce42500f | Writer: a heading that holds only a carriage return in small caps is reported. | C2-W-057, C2-W-117 |
| 104 | f6da6b165 | Writer: a no-break space at the end of a cell is written as the character. | C2-W-022, CC-9345 |
| 91 | 0de6d0870, 4734c1dd5 | Writer: a lost break at the start of a term no longer costs the definition list. | C2-W-117 |
| 124 | 84c5e8aa8 | Writer: an include without a usable path is reported as a lost node. | C2-W-124 |
| 127, second tree | 11c0e7644 | Writer: raw HTML with a format that no marker spells is reported beside its attributes. | C2-W-117, C2-W-124 |

The commit "Engine: keep the type ratchet with the new helpers" moves helpers and changes no output. The commits that start with "Tests:" only change the expectations listed next.

### Expectations that changed

| Test | Old | New | Rule |
|---|---|---|---|
| `MarkdownExtensionHeadings8736Test` (1) | escaped inner table | its text | comment 84 |
| `LeadBreakAttributes7984Test`, `HeadingLeadBreaks7997Test` | break and its field | break only | comments 117 and 128, C2-W-124, pinned by CC-9433 |
| `LoneEmptyTextTest` (3), `StandingHosts9560Test` (1) | the paragraph, cell or table is lost | the empty text is lost | C2-W-124: the report stands at the node that did not read back, not at a wrapper |
| `LeadBreakAttributes7984Test` (2), `BlankLineSoftBreakTest` (2), `UnreadableShapesTest` (1) | a blank line in front | none | comment 132, pinned by CC-9502 |
| `LostBreakText8742Test` (4) | the term on a line below `::`, the list lost | the term behind `::`, the break lost | comment 91, C2-W-117 |
| `HtmlBreakAttributes7250Test` (1) | `lang` only | `lang` and `dir` | comment 139, C2-W-117 |

`WriterClauseCasesTest::KNOWN_FAIL` lost CC-9345, CC-9433, CC-9502 and CC-9539, because these cases pass now.

## Tests

All run with `-d pcov.enabled=0 -d memory_limit=3G`, each file in its own process, on the final code.

| Folders | Tests | Assertions | Failures |
|---|---|---|---|
| Writer, Html, and the files directly in `tests/` | 12,083 | 120,206 | 0 |
| Import, Export, Snippet, Render, PublicApi, Conformance | 22,344 | 171,426 | 109, the same list as on the base |
| all other folders | 23,330 | 263,916 | 0 |

The 109: `ImportFixturesTest` 89, `DjotAttributeKeys6557Test` 8, `GfmControlUrl7212Test` 5, `SharedImportCauses7831Test` 4, `GfmImportBatch6PortTest` 3. They were compared name by name with a worktree of the base. I did not look for their cause.

- phpcs on the whole repository: clean.
- phpstan with the repository configuration (`src/`): one error in `src/Writer/Width.php:42`, which the base has too, and the errors about `Dom\*` classes, which PHP 8.3 does not have.
- `check-complexity.php`: 0 over 15. `check-type-ratchet.php`, `check-internal-types.php`, `generate-tables.php --check`, `generate-api.php --check`, `check-spec-pin-is-tag.sh`: pass.
- `writer-gates.php` (tokens 2): 2,304 inputs, 0 failures. `writer-gates.php random 3000 7`: 0 failures, output equal to the base.
- Not run: anything on PHP 8.4, `fuzz.php`, `linearity.php`, the consumer smoke scripts, the ledger and fixture scripts (`check-ledger-refs.mjs`, `import-fixture-ratchet.py`), a codex review.

## Repro

Save as `repro.php` and run `php repro.php` in the root of a checkout.

```php
<?php // php repro.php, from the root of a checkout
require getcwd() . '/vendor/autoload.php';
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Export\MarkdownExporter;
use MarkupCarve\Carve\Test\Support\Opts;
$t = static fn (string $v): array => ['type' => 'text', 'value' => $v];
$n = static fn (string $type, array $c, array $f = []): array => ['type' => $type, 'children' => $c] + $f;
$w = static function (string $name, array $block): void {
    $r = Carve::writeWithDiagnostics(Opts::document(['type' => 'document', 'astVersion' => '3.0', 'children' => [$block]]));
    echo "$name: ", json_encode($r->source), ' ', implode(', ', array_map(static fn ($d) => $d->code->value . ' ' . $d->path, $r->diagnostics)), "\n";
};
$i = static function (string $name, string $s, string $from): void {
    echo "$name: ", json_encode(Carve::importDocument($s, ...Opts::import(['from' => $from]))->source, JSON_UNESCAPED_SLASHES), "\n";
};
$m = static function (string $name, string $s, array $o = []): void {
    echo "$name: ", json_encode((new MarkdownExporter())->export(Carve::parse($s), Opts::of($o))->output, JSON_UNESCAPED_SLASHES), "\n";
};
$p = static fn (array ...$c): array => $n('paragraph', $c);
$diff = Carve::renderDiff(Carve::parse("| a |\n^ y"), Carve::parse("| a |\n^ x `</caption>`{=html} w"), Opts::of(['rawHtml' => true]));
echo '82: ', trim(explode("\n", $diff)[1]), "\n";
$m('85', "::: list-table \"C ^[one]\"\n- - ^[two]\n:::\n");
$m('102', "<javascript:1>\n", ['profile' => 'comment']);
$cell = $n('table_cell', [$n('cell_paragraph', [$t('x'), ['type' => 'non_breaking_space']])], ['header' => false]);
$w('104', $n('table', [$n('table_body', [$n('table_row', [$cell])])], ['columns' => [['type' => 'table_column']]]));
$w('108', $p($t('x'), $n('span', [$t('^{t="^["}^[a]')], ['attrs' => ['classes' => ['c']]]), $t('')));
$w('112', $p($n('emphasis', [['type' => 'comment', 'form' => 'braced', 'value' => '%}']])));
$w('117', $p($t('w'), ['type' => 'soft_break', 'attrs' => ['classes' => ['x']]]));
$w('124', ['type' => 'include', 'path' => '']);
$w('127', $p(['type' => 'raw_inline', 'format' => '=1', 'value' => '<b>', 'attrs' => ['classes' => ['c']]]));
$w('132', $p(['type' => 'soft_break'], $t('<===>')));
$w('139', $p($t('q'), ['type' => 'hard_break', 'attrs' => ['classes' => ['x']], 'lang' => 'en'], $t('w')));
$w('147', $n('heading', [$n('small_caps', [$t("\r")])], ['level' => 2]));
$i('155.1', "{#a}\n```=html\nx\n```\n", 'djot');
$m('155.2', "::: list-table\n- - ::: |\n    a\n    b\n    :::\n:::\n");
$i('155.3', "a@b.c\\.d\n", 'gfm');
$i('155.4', '<section class=footnotes><ol><li id=x>a</ol></section><section class=footnotes>b<ol></ol></section>', 'html');
$i('155.5', '<section class=footnotes><ol><li id=x>a <a data-footnote-backref></a>b</ol></section>', 'html');
```

Base:

```text
82: <caption><del class="carve-diff">y</del><ins class="carve-diff">x </ins><ins class="carve-diff"></caption></ins><ins class="carve-diff"> w</ins></caption> w</caption>
85: "|  |\n| --- |\n| [^1] |\n\nC [^2]\n\n[^2]: one\n[^1]: two\n"
102: "[javascript:1]()\n"
104: "| x\\  |\n" structure-unspellable /children/0/children/0/children/0/children/0/children/0/children/1
108: "x\\[\\^\\{t\\=\\\"\\^\\[\\\"\\}\\^\\[a\\]\\]\\{\\.c\\}\n" structure-unspellable /children/0/children/1, field-unspellable /children/0/children/1/children/0/value
112: "\/{% %} %}\/\n" structure-unspellable /children/0/children/0, field-unspellable /children/0/children/0/children/0/value
117: "w\n" structure-unspellable /children/0/children/1, field-unspellable /children/0/children/1/attrs
124: "{{ \"\" }}\n" field-unspellable /children/0/path
127: "`<b>`{==1}\n" field-unspellable /children/0/children/0/attrs
132: "\n\\<\\=\\==>\n" structure-unspellable /children/0/children/0
139: "q\\\nw\n" field-unspellable /children/0/children/1/attrs
147: "== \r\n" structure-unspellable /children/0/children/0, field-unspellable /children/0/children/0/children/0/value
155.1: "```=html\nx\n```\n"
155.2: "|  |\n| --- |\n| a\\ b |\n"
155.3: "[a@b.c](mailto:a@b.c).d\n"
155.4: "b\n\n[^x]: a\n"
155.5: "[^x]: a b\n"
```

Branch:

```text
82: <caption><del class="carve-diff">y</del><ins class="carve-diff">x </ins><ins class="carve-diff"></caption></ins><ins class="carve-diff"> w</ins></caption>
85: "|  |\n| --- |\n| [^1] |\n\nC [^2]\n\n[^1]: two\n[^2]: one\n"
102: "javascript:1\n"
104: "| x\u00a0 |\n" structure-unspellable /children/0/children/0/children/0/children/0/children/0/children/1
108: "x[\\^\\{t\\=\\\"\\^\\[\\\"\\}\\^\\[a\\]]{.c}\n" structure-unspellable /children/0/children/2
112: "{\/{% %} %}\/}\n" field-unspellable /children/0/children/0/children/0/value
117: "w\n" structure-unspellable /children/0/children/1
124: "{{ \"\" }}\n" structure-unspellable /children/0
127: "`<b>`{==1}\n" structure-unspellable /children/0/children/0, field-unspellable /children/0/children/0/attrs
132: "\\<\\=\\=\\=\\>\n" structure-unspellable /children/0/children/0
139: "q\\\nw\n" field-unspellable /children/0/children/1/attrs, field-unspellable /children/0/children/1/lang
147: "== \r\n" structure-unspellable /children/0, structure-unspellable /children/0/children/0, field-unspellable /children/0/children/0/children/0/value
155.1: "{#a}\n```=html\nx\n```\n"
155.2: "|  |\n| --- |\n| a<br>b |\n"
155.3: "[a@b.c.d](mailto:a@b.c.d)\n"
155.4: "::: footnotes\n\n:::\n\nb\n\n[^x]: a\n"
155.5: "[^x]: ab\n"
```

84 and 87 need the command line, because it claims the extension:

```text
$ bin/carve render --to markdown --report-losses --extensions '["carve.listTable"]' 84.crv
base:    | \|  \|  \| \| --- \| --- \| \| a \| b \| |
branch:  | a b |

$ bin/carve render --to markdown --report-losses --extensions '["carve.listTable"]' 87.crv
base:    warning snippet-unresolved No snippet is named "$gone". Wrote the use as text.   (twice)
branch:  the same warning once
```

## Spec repository before and after

All 1,322 `.crv` and `.md` files: HTML, `fmt`, the writer on the decoded tree, lint, GFM and Djot import, Markdown export (plain, with `carve.listTable`, with `comment`), ANSI export with `comment`, and a diff against the file with one more paragraph. Output and reports were compared as one value: 14,542 values, no difference. The repository has no HTML input in these files, so the HTML import is covered by the tests only.

The clause cases do change: CC-9345, CC-9433, CC-9502 and CC-9539 pass. CC-9392 now has the right source and still one report too many.

## Time

Milliseconds, best of three, 128 KB unless noted. Runs of the same code differ by up to about 20 percent.

| Input | Base | Branch |
|---|---|---|
| fmt, ordinary document | 1019 | 978 |
| writer, ordinary document | 1137 | 1095 |
| Markdown export, ordinary document | 330 | 311 |
| ANSI export, ordinary document | 179 | 178 |
| HTML, ordinary document | 228 | 230 |
| diff, ordinary document | 1550 | 1584 |
| Djot import, ordinary document | 2087 | 2064 to 2431 |
| GFM import, ordinary document | 2366 | 1967 to 2126 |
| 84 repeated | 286 | 292 to 320 |
| 102 repeated (98 KB, the limit of the profile is 100,000 bytes) | 142 | 160 |
| 82 repeated (32 KB) | 991 | 1048 to 1128 |
| 155.1 repeated | 238 | 553 to 681 |
| 155.3 repeated in one paragraph (48 KB) | 628 | 564 |
| 155.5: 32 KB of notes behind 128 KB of paragraphs | 1385 | 1080 to 1215 |
| 117 and 132 repeated | 434 | 438 to 464 |
| 91 repeated | 231 | 215 to 231 |
| 139 repeated | 198 | 207 to 216 |
| 112 repeated | 988 | 505 to 532 |
| 108 repeated | 3444 | 399 to 410 |
| 147 repeated | 365 | 387 to 412 |
| 127 repeated | 323 | 397 to 432 |

- 155.1 costs more because the attributes are now read and written. It stays close to linear: 157, 339, 693 and 1605 ms for 48, 96, 192 and 384 KB.
- 155.3 in one paragraph of 96 KB was refused on the base with the limit of 16,384 inline candidate positions. It is imported now, in 1.2 s, since the address counts for fewer positions. The limit itself is unchanged.
- Not timed on repeated input: 85, 87, 104, 124, 144, 155.2, 155.4.

## Right on the base already

| Comment | Output seen |
|---|---|
| 83 | `{/ \%% z/}a` in the cell |
| 86 | `</#H>` with and without the extension |
| 88 | `[A b](#a-b)` with and without the extension |
| 89 | the div stays in all four rows; only `/attrs` or `/lang` is reported |
| 92 | the heading is left out, `structure /children/0` |
| 95 | only `/children/0/children/0` |
| 96 | `/attrs`, then `/dir` |
| 97 | the input gives `^\[!\[^\[][\^][[]![\[^\]%%](u)`; the rest is for the script of the spec |
| 98, first tree | only the extension |
| 99 | `<p>q[^f] [a][h]</p>` |
| 105 | one `import-structure-repaired`, "Empty heading dropped", in an item, a quote and a div |
| 107 | CC-9401 to CC-9407, CC-9409 and CC-9410 pass |
| 109 | the span stays in both trees; only the text with the line feed is reported |
| 111 | `![a](u)` stays; the link-like text is escaped |
| 114 | `{*[\[a\](u)](u) %% q*}` |
| 116 | the pair alone reports `structure /children/0/children/1`; the rest is a change to CC-8155 |
| 118 | the three expected reports only |
| 121 | `structure /children/0` |
| 122 | `/children/0/children/0` alone in both trees |
| 126 | one report |
| 131 | the fourth report, `/children/0/children/0/children/1/children/1/rowspan`, is there |
| 142 | the three expected reports |
| 143 | `{#x}` directly above `b`, both nodes reported |
| 146 | both breaks of the caption of the code block are reported |

## Still open

Cases the spec does not block:

- **103, CC-9340 and CC-9341.** A span behind a lost blank in a heading or a term is written `x[\^{t="^["}^\[a\]]{.c}`, expected `x[\^\{t\=\"\^\[\"\}\^\[a\]]{.c}` (C2-W-088). In a paragraph it is right: there the tree goes through `FlatSlots`, which takes the blank out first. A heading and a term report the blank in `BlocksRules6::loseLeadingBlank()` without taking it out.
- **112 in a caption, CC-9392.** The source is right now. The emphasis is still reported beside the value of the comment.
- **113, CC-9390.** The third cell is `[{%%} %}]` and the span is reported. The repair of the table row writes the row from its read-back. Deep change.
- **127, first tree.** The highlight around such raw HTML is not reported when a later block loses something: the read-back looks at the lost block only.
- **133.** An extension that reads back in a cell is reported when another cell loses something.
- **135.** The import writes `@u@u\_[^1]` and `fmt` changes it to `@u@u_[^1]`.
- **138, first input.** 0 images, expected 20. A change of the bracket reading, well above 150 lines.
- **140.** First tree: written `| [x](a`b) \| ^ \| t`u | ^ | | ^ | ^ |`, another source than in the comment, and `r` has no report. Second tree: `/children/3/rowspan` is reported although it reads back.
- **141.** The paragraph is named, not its empty text. The number of `>` lines needs a decision.
- **145.** The lost `role` below a section has no report.
- **149.** All spellings stay as written. The comment itself says that its expectation is not checked against a clause.
- **151.** `plus-refused` has an empty path. No clause names this rule.
- **152.** Wider than the comment: a heading, a quote or a paragraph beside a marker with only a carriage return is lost silently. Only tasks are handled.
- **157, item D.** Not measured here. The comment says that PHP names `/attrs`, where C2-W-136 favors the exact key.

Blocked by a pinned case:

- **90 and 136.** A pair, link or span around a blank line loses its marks. Reporting the container takes about 10 lines, but CC-9480 and CC-9481 state complete lists without it. I took the change back. These two cases have to change first.

Left out, because the comment asks for a ruling, a clause, spec data or another engine:
81, 98 (second tree), 100, 101, 106, 110, 115, 119, 120, 123, 125, 129, 130, 134, 137 (PHP is right), 138 (second and third input), 141 (source), 148, 150, 153, 154, 156, 157 (items B, C and F).

## Points that did not match the task or the spec

- **Comment 139 and CC-9433.** 139 asks for every lost field of a break, 117 for none. Both hold: a break that is lost is one report, a break that stands reports each field.
- **CC-9402 and CC-9502.** One keeps the blank line for a lost leading break, the other has none. The branch follows both: the line stays where the text behind the break opens with a blank. A sentence in the spec would help.
- **CC-9524 and CC-9539.** One reports the `value` of a lone empty text, the other the text. The branch passes both.
- **Comment 132** has `\<\=\==>` for PHP; with the blank line gone the escapes are the expected ones too.
- **Comment 91 and CC-9342.** CC-9342 states the lost list for a term of a soft break and a no-break space. The fix keeps that: no-break spaces alone are no content (C2-W-022). Writing `::` and the no-break space would keep the list too, so the case could be looked at again.
- **Comment 124** names only the empty path. A path with a line feed reads back as a paragraph as well and now has the same report.

## Cases for the spec

No shared case was found for these in the writer cases. Trees are the children of the document.

| From | Input | Expected | Clause |
|---|---|---|---|
| 108 | paragraph: text `x`, span `.c` with the text `^{t="^["}^[a]`, empty text | `x[\^\{t\=\"\^\[\"\}\^\[a\]]{.c}`; `structure /children/0/children/2` | C2-W-088, C2-W-117 |
| 112 | paragraph: emphasis around a braced comment `%}`; the same with a strong | `{/{% %} %}/}`, `{*{% %} %}*}`; `field /children/0/children/0/children/0/value` | C2-W-069 |
| 117 | paragraph: text `w`, soft break with the class `x` | `w`; `structure /children/0/children/1` | C2-W-124 |
| 128 | tight list, item with a paragraph: soft break with the id `q`, text `x` | `- x`; `structure /children/0/children/0/children/0/children/0` | C2-W-124 |
| 91 | definition list: term with a soft break and the text `b`, description `c` | `:: b`, `: c`; `structure /children/0/children/0/children/0` | C2-W-117 |
| 124 | include with the path `""` | `{{ "" }}`; `structure /children/0` | C2-W-124 |
| 127 | paragraph: raw inline `<b>`, format `=1`, class `c` | `` `<b>`{==1} ``; `structure /children/0/children/0`, `field /children/0/children/0/attrs` | C2-W-117, C2-W-124 |
| 139 | paragraph: `q`, hard break with the class `x` and `lang` `en`, `w` | `q\`, `w`; `field` at `/attrs` and `/lang` of the break | C2-W-117 |
| 147 | heading, level 2: small caps with a carriage return | `== ` and the carriage return; `structure /children/0`, `structure /children/0/children/0`, `field` at the value | C2-W-057, C2-W-117 |
| 82 | diff, `rawHtml`: caption `y` to ``x `</caption>`{=html} w`` | ` w` once | C2-H-221 |
| 102 | `<javascript:1>`, Markdown and ANSI, `comment` | `javascript:1`, no link, no style | C2-H-163 |
| 155.4 | see the repro | `::: footnotes` block before `b` | C2-M-064 |
| 155.5 | see the repro | `[^x]: ab` | C2-M-063 |
| 84, 85, 87, 155.1, 155.2, 155.3 | see the repro and the comments | the outputs above | no clause found; the comments state them |

DONE
