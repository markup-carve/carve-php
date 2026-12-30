# Command line

These commands use Composer's `vendor/bin/carve` proxy in a dependent project. Inside this checkout, use `php bin/carve` instead.

```
vendor/bin/carve [render] FILE...           HTML
    --to=html|markdown|plain|ansi             output format
vendor/bin/carve ast FILE...                AST JSON
vendor/bin/carve diagnostics FILE...        diagnostics
vendor/bin/carve lint FILE...               lint findings (--llms for one rule-grouped summary)
vendor/bin/carve fix FILE...                apply the lint fixes (--write to replace the files)
vendor/bin/carve fmt FILE...                canonical form
    --check  --diff  --write|-w  --normalize  --align-tables  --from-ast
vendor/bin/carve flatten FILE...            the document with its includes expanded, as one source
vendor/bin/carve migrate-ast FILE...        a stored 1.x, draft or 2.x AST JSON tree as AST 3.0 JSON
vendor/bin/carve import --from=html|markdown|gfm|djot|bbcode [--raw-html] [--math] [--list-table] [--adapter=NAME] FILE...
vendor/bin/carve import --from gfm --directory SRC --output DST
vendor/bin/carve merge [--json | --keep-layout] BASE OURS THEIRS   three-way merge of three files
vendor/bin/carve git diff|merge ...         drivers that Git calls (see the README)
```

`carve merge` merges three source files through `Carve::mergeTree()` (C2-T-065). A clean merge writes canonical
Carve and exits 0. A conflict exits 1 with `carve[merge-conflict]:` on standard error and no standard output; with
`--json`, the merged or conflicted result is JSON on standard output. Missing files and bad flags exit 2. The command
takes no standard input and no `--write`. A first operand `merge` names a file only when that file exists and fewer
than three operands follow it.

`--keep-layout` keeps the source layout of OURS outside the changed blocks: the command builds
`Carve::createSourcePatch()` from a `Carve::parseWithLayout()` snapshot of OURS to the merged tree and writes OURS with
that patch applied. When no safe patch exists it writes the canonical output, exits 0 and prints one warning line on
standard error. `--keep-layout` cannot be combined with `--json`.

`carve --help` (`-h`) lists every flag, and `carve COMMAND --help` those of one command. `carve --version` (`-V`)
writes `carve-php` and the package version, as `carve-php 0.2.4` (C2-T-081); a script that needs only the version
takes the text after the first space.

The flags of each command are the rows of the shared catalog `spec/data/cli.json`, plus the engine flags that catalog
lists for carve-php (C2-T-003): `render --to`, `--color`, `--xhtml` (`-x`) and `--strip-authored-style`, `import
--directory`, `--math`, `--highlight`, `--superscript` and `--abbreviations`, and `--option NAME=JSON` on every command but
`import` and `merge`. Unknown flags are usage errors.

`--option` sets an option of the [library](api.md) by its name, as in `carve lint --option 'platforms=["github"]'`. It may
be repeated; where a name is given twice, or once as its own flag, the last one wins. A name the library does not know and
an option the command does not read are usage errors (C2-T-005), and so are the options `extensions` and `renderers` next to
`--extensions` or `--extension-options`. `migrate-ast` reads no option.

`lint --llms` writes one summary of the findings of all files instead of one line per finding: the count, then per rule
its clauses, a fix hint and up to eight `line:column` positions (C2-T-062). It does not change the exit status and
cannot be combined with `--json` or `--fix`. Every switch `--NAME` also takes the form `--no-NAME`, which turns it off (`--no-sections`, `--no-smart-typography`,
`--no-raw-html`); the last of the two wins. Common flags: `--json`, `--includes`/`--no-includes`, `--include-root=DIR`, `--report-includes FILE` for the include record, `--rules=JSON` and `--platforms=JSON`.

`ast` takes `--positions`, `--envelope` and `--view parsed|render`. `render` also takes `--id-prefix PREFIX`, `--soft-break newline|space|br` and `--heading-shift N` (also with `--to markdown`), and the switches and values of these [library options](options.md):
`--labels JSON`, `--mode interactive|static`, `--profile full|article|comment|minimal`, `--roundtrip`, `--sections`,
`--smart-typography`, `--social JSON`, `--source-lines`, `--symbols JSON` and `--url-policy JSON`. With `--to plain` or
`--to ansi`, `--social` is a usage error, as those exports write no links for mentions and tags. `render` and `import`
take `--report-losses FILE`, which writes the losses as JSON (`-` is standard error; a directory import
writes one entry per Markdown file, before it creates `--output`, so the report cannot go inside it;
`migration-report.json` is always written there), `--allow-loss CODE`
(repeatable) and `--max-render-losses N`. A report path that leads to an input, to `--output` or to the other report,
also through a link, is a usage error, and the run writes nothing. With `--to markdown`, `plain` or `ansi`, `--allow-loss` also takes the export's own
loss codes, such as `list-style-dropped` and `table-span-flattened`; `--to html` and `import` refuse them. `lint` also takes `--heading-ids=off|keep-case|lower|ascii|ascii-lower|ascii-strict|ascii-strict-lower`,
`--ignore FILE`, which leaves out the findings of that file, and `--upgrade`. `--upgrade` enables rules whose [catalog](../spec/data/lint-rules.json) default is `upgrade`.
A frontmatter declaration below 0.2 also enables them. Explicit `--rules` settings take precedence (C2-W-156).
For example, `carve lint --upgrade` reports `deprecated-bare-underline` for `_x_`. Djot rules stay off unless
selected by id, for example with `--rules='{"djot-emphasis-underscore":"on"}'`.

`carve lint` reports the separator row of a pasted Markdown table, such as `|---|`, as `markdown-table-separator-row`
when every cell has three or more hyphens. The rule is on by default and has no fix: mark the header cells with `|=` and
delete the row, or convert the table with `carve import --from gfm`. A row with a shorter run gets the migration notice
`deprecated-separator-row`.

`render`, `ast`, `lint` and `fmt` take `--extensions=JSON`, a list of standard extension names from the
[catalog](extensions.md) (`render` uses their standard renderers), and `--extension-options=JSON`, their renderer
options keyed by name: `carve render --extensions '["carve.tabs"]' --extension-options '{"carve.tabs":{"mode":"aria"}}'`.
An unknown name, or options for an extension the list does not name, is a usage error.
`-` reads standard input. A file is a path, also written as `file:///PATH`; `php://stdin` is `-`, and `--output` and the
report flags also take `php://stdout`. Every other PHP stream wrapper, such as `compress.zlib://`, `php://filter` or
`http://`, is a usage error: unpack or fetch the file first and pass it on standard input.

`snippet-in-heading-id` reports a snippet use that contributes to an unauthored heading id. `carve fix` adds an id
line based on the heading's authored text and updates direct links and cross-references to the old id. It leaves the
heading alone when the new id is taken, another heading's id could shift, or a reference cannot be safely rewritten.

Exit codes: `0` done; `1` a lint finding other than a hint, a file that `fmt --check` or `fmt --diff` would change, or
a write loss of `fmt`; `2` a usage or input error. With `--strict`, `lint`, `fix` and `render` exit `1` on any reported
entry, hints included. `import` never fails on a loss by default: it writes the nearest source, prints each loss
(`field-unspellable`, `structure-unspellable`, `image-alt-unknown` and the importer's own) on standard error and exits
`0`. Only a `writer-refused` loss, a block group the writer stopped, fails the file with `carve[writer-refused]` and
status `1`. Pass `--strict-losses` to fail on any loss with `carve[render-loss]` (C2-T-034).
