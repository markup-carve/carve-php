# Changelog

All notable changes to carve-php are documented in this file.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).
This project uses [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

Entries for 0.1.8 and earlier are in [CHANGELOG-0.1.md](CHANGELOG-0.1.md).

## [Unreleased]

## [0.2.4] - 2026-12-31

carve-php 0.2.4 keeps more of your document when formatting, importing and exporting, caps includes at 1,000 per document and can draw charts from tables.

### Breaking

- One expansion reads at most 1,000 includes, refused ones counted too. Past the cap an include stays unexpanded and `include-budget` reports it. The `count` argument of `Includes` lowers the cap and cannot raise it, so split a document that needs more (#7874, markup-carve/carve#8821).
- Composer requires the `ctype` and `mbstring` extensions, which the parser and the renderers already called. Enable them, or install a polyfill that provides them (#7947).
- Composer refuses `php-collective/djot` 0.1.38 and later, which stopped Djot import with a fatal error. Stay on 0.1.37 until a later release supports them (#8042).
- The command line refuses an option named with `--option` that the command does not read; `lint`, `fix`, `migrate-ast` and `fmt` used to ignore some of them. It also refuses `--option extensions` and `--option renderers` next to `--extensions` or `--extension-options`. Remove the option the message names (#7653, #7656).
- Reading a tree refuses a registered extension node that lacks a required slot, one with an empty required field, and a fallback that holds another extension. Correct stored trees with that shape (#7703, #7786, #7815).

### Fixes

- A straight quote behind a colon or an equals sign closes when a space, the end of the text or closing punctuation follows, so `"Note:"` no longer ends in an opening quote. Re-check pinned HTML with such quotes (#7813, markup-carve/carve#8734).
- An image keeps percent signs in its alt text, also over several lines, behind an unclosed note and in a long paragraph. Images and notes read the same behind any number of unclosed openers (#7709, #7714, #7738, #7756, #7779, #7784, #7788, #7804).
- A `+` region keeps the attached description lists, comments and quote captions of its target and ends where the target ends. A standalone `+` ends a code fence or comment block that opens left of the item's content column (#7648, #7649, #7651, #7673, #7680, #7684).
- A tab behind a list or description marker counts in the content column, a task box below a merged marker line is read, and a mark beside a braced comment that does not form stays a mark (#7647, #7727, #7735, #7781).
- Snippets expand once in the caption of an include, and a snippet copy keeps its content, attributes and languages and resolves its references in the file of its definition (#7559, #7735, #7740, #7764, #7772, #7775, #7836).
- Included footnotes keep one backlink in their last paragraph and are numbered once, includes in the definitions outside a selection expand, and each render loss of included content names the include sites (#7881, #7888, #7892).
- An extension written as its fallback keeps its attributes, language and direction on a wrapping `<div>` or `<span>`, and an extension copied by a glossary, an index or a table of contents keeps its own (#7639, #7710, #7711, #7757, #7771, #7775, #7799, #7815).
- The panel of a tab carries the authored id, classes and other attributes of its tab, so a link to the tab has a target (markup-carve/carve#8880). The PlantUML renderer writes the attributes and the title of its fence (#7944, #7950).
- A reference in an included file takes its attributes from the definition in that file. The mark of a footnote carries its language and direction (#7817, #7947).
- List tables keep their caption where a profile refuses the extension, number the notes of the caption first and resolve their references in every export (#7850, #7900, #7911).
- A `chart` or `vega-lite` fence whose JSON holds `<!--<script>` no longer hides the content behind it (#8035).
- A claim transform can return the node it claimed as a child without overflowing the stack. One that throws keeps the core node and reports `extension-transform-failed` instead of ending the parse (#7652, #7736, #7765, #7921, #7924).
- The index links a term of a snippet definition where the snippet is used, and counts everything it writes against its size budget (#7810, #7828, #7834, #7868).
- With `strictLosses`, a render is refused on every loss, also when `maxLosses` is 0 or a document transform failed. The command line reports render losses at the same places as the API (#7844, #7846, #7852, #7857, #7960).
- A render loss inside an extension that is written as its fallback is located in `fallback`, not in `children` (#7733).
- Tables keep supplied `colspan` and `rowspan` counts beside authored span marks, and tree equality compares them, so an edit that changes one no longer gives an empty source patch (#7948).
- HTML round trips write a `div` carrier only where no other attribute marks the `div`, and a line block measures its spaces before bidirectional controls are filtered (#7584, #7636).
- The writer uses the same rules as the parser for delimiters, brackets, line starts and punctuation, and adds a backslash only where the text needs one. Text that five default lint rules report keeps exactly one escape. Re-check pinned `carve fmt` output (#7555, #7556, #7557, #7558, #7562, #7587, #7623, #7631, #7640, #7641, #7644, #7655, #7657, #7660, #7661, #7663, #7666).
- Arrows, carets, pipes, braces and notes in front of a link keep the escapes they need and read back unchanged (#7665, #7669, #7672, #7681, #7696, #7701, #7717, #7737, #7743, #7760, #7767, #7793, #7794, #7797, #7803, #7807, #7816, #7818).
- The writer keeps your spelling of captions, titles and other inline slots where it reads back. Where nothing else reads back, it escapes the punctuation of the affected text in one step instead of dropping a node (#7637, #7638, #7642, #7654, #7659, #7686, #7819, #7830, #7860).
- A line comment stays on its own line and is left out and reported in a line block. Formatting no longer moves the lines of a braced comment (#7560, #7643, #7762, #7782, #7838, #7867).
- `fmt` indents the lazy lines of a list in a `::: >` quote also when a comment stands between the closing fence and the caption (#8026, markup-carve/carve#8977).
- A line break in a pipe table cell is written as a continuation row, and HTML import keeps a `<br>` in such a cell as a hard break. A row whose breaks would add more than 10,000 empty cells gets spaces, with a report (#7814, #7822, #7894, markup-carve/carve#8738).
- The writer puts an empty comment into an empty list item, description or term, so the list around it reads back. Blank blocks and line breaks in front of the content no longer end the list (#7825, #7862, #7869, #7886, #7895, #8009).
- A blank line in a code span is written as spaces, with a report, instead of breaking the span. A code span stays whole when its lines are joined (#7875, #7889).
- The writer keeps a heading that starts with a line break, also when a carriage return and a line feed in front of its content stand in two nodes of a supplied tree or have blanks between them (#8005, #8025, markup-carve/carve#8958).
- An inline extension is written in its source form only where that form reads back in its place, and as its fallback otherwise. A field without a spelling no longer costs the whole extension (#7687, #7691, #7702, #7770, #7771, #7880, #7901, #7909, #7913).
- A supplied `colspan` without span marks is written as at most 1,000 columns, with a report. ProseMirror conversion applies the same limit in both directions, so a small document no longer runs out of memory (#7986, #7993, markup-carve/carve#8946).
- The writer reports each lost node, field, line break and text once, at its own place in the tree. Losses beside another loss, behind a line comment, in line blocks and in the document's own fields used to go unreported (#7627, #7667, #7677, #7708, #7782, #7808, #7829, #7832, #7854, #7856, #7906, #7922, #7953, #7958, #7992, #7995, #7998, #7999, #8007).
- It also reports the losses in a caption below a section, soft breaks at the end of a caption, and arrows that the text beside them takes (#8013, #8015, #8019).
- Table losses are reported at the cell, comment, group or span that is lost, not at the whole table, also where a code span joins two cells. A table, a code block or a figure that reads back is not reported (#7910, #7923, #7927, #7930, #7932, #7934, #7952, #7962, #7967, #7971, #7983, #7988, #8021).
- Text beside a lost node keeps its escapes and no longer reads back as a link, a raw node, a comment, an arrow or an attribute (#7766, #7840, #7872, #7879, #7897, #7916, #7919, #7920, #7929, #7931, #7945, #7963, #7979, #7980, #8000, #8002, #8003).
- Links, attributes and copied citations stay in place beside another loss, or have a report (#7956, #7985, #7991, #8004, #8008, #8011).
- The writer escapes a `{%` in a mark or link text in front of a line comment when the `%}` stands behind the mark. The text between them used to become a comment (#7806, #8016, #8020).
- `fmt` no longer reports a whole list and its later items as lost, or escapes those items, when a list marker holds only a carriage return and another line ends in one too (#8027, #8029).
- The writer puts braces around a span whose text holds its own mark at an edge (`{*/*a/*}`), and leaves them out where one backslash is enough. Text is written the same whatever stands beside it (#8043).
- A second `carve fmt` no longer drops a backslash before a bracket in a paragraph whose brackets reach the inline nesting limit (#8017).
- `comment-in-reference-label` follows the parser: it reads code spans, notes, images and wrapped lines before it reports a comment (#7632, #7668, #7683, #7688, #7694, #7700, #7704, #7719).
- Lint checks joined table rows by their source, reads the fallback of an extension in link text, and ties findings to the included file they stand in. `formatWithDiagnostics` lists parse findings in source order. Lint control comments and the checks of colon fences follow the source when an extension drops or moves part of what it claims (#7629, #7638, #7676, #7720, #7727, #7736, #7742, #8036).
- `colon-fence-length-mismatch` no longer takes a colon run inside a comment, code or raw block for the closer of a container, so it also reports a container that has no other closer (#8038).
- `deprecated-separator-row` no longer reports a row below a head, a colon between hyphens or a no-break space (#8030, markup-carve/carve#8881).
- `carve fix` leaves out a fix that would break a reference, and keeps stacked fence attributes, metadata after a fence and a lone dot in its list item (#7553, #7554, #7870, #7885).
- `carve fix` with `djot-plus-bullet` turned on leaves a `+` line alone that is code, a comment or a table row once the `+` marks around it are list items. It used to write `-` there. It rewrites every `+` bullet of a list with uneven markers, and its time grows linearly with the number of bullets (#8018, #8032, markup-carve/carve#8907).
- `renderDiff` compares the trees after document transforms, applies `softBreak`, and marks changed captions, attributes, extension slots, emptied paragraphs, unresolved references and content outside the profile (#7748, #7763, #7778, #7815, #7868, #7877, #7884, #7896).
- Markdown, plain-text and ANSI exports give each footnote of an expanded document its own label. Markdown export replaces a label that GFM does not read with `note_1`, `note_2` and so on (#7873, #7961, markup-carve/carve#8823, markup-carve/carve#8900).
- Markdown export writes the right anchor for repeated headings and for headings with footnotes, and no empty lines for dropped content. The exports report refused snippets and keep empty code lines, a final backslash and long item numbers (#7853, #7859, #7864, #7966).
- HTML and GFM import match the shared fixtures of the three engines: lists, addresses, abbreviations and whitespace reports. HTML with a no-break space beside a block no longer needs the optional Djot package (#7745, #7755, #7837, #7866, #8023).
- Djot import reads inline content, tables and attributes as djot.js does. It reports an empty heading and a `(1)` list marker that is lost, and so does Markdown import for an empty heading (#7839, #7942, #7946).
- Djot import works without `league/commonmark`. It used to stop with a fatal error, although only `php-collective/djot` is documented as needed (#8042).
- Markdown import keeps a code span directly before an HTML tag, and BBCode import ends a code tag at its own closer (#7761, #7954).
- HTML import keeps a style value that holds the character reference `&#12;` with older libxml versions, which cut it there (#7733).
- Folder import accepts a link inside its own file, and `--report-losses` writes its report for a folder too (#7887, #7941).
- `--output` keeps its file when a run fails, and keeps an input of the same name when the run has no result for it (#7964, #7969, markup-carve/carve#8913).
- Trees nested deeper than 512 levels encode to JSON, decode and convert instead of failing (#7740, #7841, #7843, #7858).
- A report path that leads to an input, to `--output` or to the other report is refused with status 2, also through a link. Before, the report replaced that file (#8054, markup-carve/carve#9001).

### Improvements

- The optional `TableChart` extension draws a bar, line or pie chart from a pipe table and keeps the table below it as the accessible data (#7972, markup-carve/carve#8921).
- The new lint rule `markdown-table-separator-row`, on by default, reports the separator row of a pasted Markdown table when every cell has three or more hyphens. `deprecated-separator-row` stays a migration notice for the shorter runs, and the two never report the same row (#8030, markup-carve/carve#8881).
- Word and Google Docs paste reads CSS page breaks as page breaks and keeps CSS comments, snippet copies and section headings around them (#7777, #7798, #7809).
- GFM import resolves links to repeated headings by their GitHub anchor (#7876).
- `lintWithDiagnostics` returns the findings with the number of include failures held back (#7561).
- HTML import names the `listTable` option where it flattens the blocks of a table cell (#7826).
- Repeated openers, nested references and small caps, claimed divs, wide tags, many attribute blocks and tables with many losses are read, written and linted in linear time (#7634, #7747, #7776, #7785, #7787, #7790, #7805, #7824, #7882, #7915, #7947, #7951, #7955, #7965, #7982, #8006, #8014, #8024).
- `fmt`, import and lint skip checks that cannot change the result (#7630, #7705, #7758, #7769, #7821, #7833, #7927, #7968, #8022).
- Formatting a line with many unclosed tags such as `<a href="x"> <b` takes time in proportion to its length; it used to grow with the square (#8039).
- The guides, the command help and the API comments match the engine on options, upgrade rules and BBCode import (#7633, #7933).

## [0.2.3] - 2026-12-17

carve-php 0.2.3 saves edited Tiptap documents reliably and reads the editor JSON of the coming Tiptap kit.

### Fixes

- `ProseMirrorToCarve` writes the documents ordinary Tiptap edits produce, as the JavaScript kit does. A quote around a footnote, an emptied heading, code over a quoted word or a space at the start of a paragraph used to throw `CarveWriteError` (#7480, #7481).
- `ProseMirrorToCarve` reads the text of comments, raw blocks and frontmatter from the node's `value` attribute as well, and a figure's image line as `carveMedia`. A coming version of the Tiptap kit saves them that way; without this the text was dropped and the figure refused (#7516).
- A new comment without a `form` saves as a line comment instead of throwing `CarveWriteError` (#7480).
- Text joined behind a line comment stays visible instead of becoming part of the comment (#7480).
- A space typed at the edge of a table cell no longer turns the table into a CSV data table. A table written as CSV or TSV keeps it, and stays CSV or TSV after an edit (#7480).
- A table cell that spans rows past the header, or rows and columns at once, leaves empty cells below it. The cells beside it used to move one column to the left (#7480).
- Links keep their destination when an edit removes the definition (#7480).
- The writer escapes punctuation behind a tag or mention also when the text after it is split into several nodes, so the name does not grow (#7480).
- A document that was loaded and saved without an edit keeps its tree, also where Carve has no exact source for it (#7480).
- An edit in one cell of a pipe table leaves the spelling of the other rows alone in a source patch (#7477).
- The writer keeps more text in its shortest spelling and reads it back unchanged: underline before a tag or mention, literal hyphens between dashes, spans that hold only a comment, and a definition-like start of a paragraph (#7497, #7504, #7511, #7513, #7514).
- A `---yaml` block later in a document keeps its type, a caption that ends in a hard break is followed by one blank line, and empty lines of a CSV or TSV table in a container have no trailing spaces (#7486, #7493, #7502).
- HTML output applies the URL policy consistently to bytes outside printable ASCII and to lists of URLs (#7510).
- Images in a tight list item keep their paragraph when a lone carriage return follows (#7482).
- A list item at the nesting limit is read by its marker, so a different bullet no longer counts as a sibling (#7515).
- GFM import keeps an indented line that looks like a definition as text. Djot import respects quoted attributes in inline content and keeps the lazy text of a task after a nested quote (#7474, #7475, #7518).
- Lint reports bidirectional controls in visible titles and quoted code, checks the indentation of bare `.` markers, and reads opener lines with CRLF correctly. Its columns skip a byte-order mark (#7487, #7492, #7499, #7501).
- Loss reports from rendering, formatting and includes point at the exact place in the source, and a degraded image counts once (#7485, #7494, #7498, #7499, #7503, #7512).
- Editor saves encode whitespace in link and image addresses, retain destinations after heading deletion and handle Windows line endings (#7523, #7524, #7526).
- Standalone images keep multiline alt text, even when a line resembles a table or thematic break (#7527, #7538).
- The writer preserves literal carets before hard breaks, avoids extra escapes around adjacent emphasis and keeps empty quoted table records (#7521, #7522).
- Lint flags comment-shaped emphasis only when literal stars appear at both ends of the same span (#7525, #7528).
- HTML keeps ordinary attributes alongside lowercase semantic span keys (#7537).
- Writer diagnostics identify the missing inline element even after intact text and no longer report surviving code as lost (#7534, #7540).
- Stanzas inside quotes and list items keep every continuation line, including multiline math and code, in the enclosing quote or item (#7549, #7550).
- A paragraph after a typed lead keeps its boundary, and a lone carriage return that empties a heading, task or footnote marker reports the lost structure or field at the right path (#7545, #7548).

### Improvements

- New opt-in `carve git diff` and `carve git merge` drivers compare and merge `.crv` files by document tree. Rewrapped prose merges cleanly, competing edits and deletions against edits conflict with markers, and our file stays intact otherwise. The README shows the Git setup (#7542, #7543, #7544).
- HTML round trips preserve frontmatter formats, attributes and values (#7519).
- Div and code fence openers accept attributes and merge them with preceding attributes (#7529).
- Style checks are opt-in, and six lint checks now use context to reduce false positives (#7530).
- Parsing and linting avoid repeated scans of malformed attributes. Blocks with many attribute keys parse in linear time (#7531, #7535).

## [0.2.2] - 2026-12-14

### Fixes

- **The writer and formatter preserve more authored structures and recover more supplied trees.** Escaped braces, code runs, nested text, captions, extension carets, list markers and terminal line breaks survive read-back; code losses and empty paragraphs receive accurate diagnostics (#7393, #7394, #7397, #7405, #7415, #7420, #7433, #7434, #7437, #7440, #7441, #7446, #7454, #7458, #7460, #7463, #7464, #7465, #7466).
- **Djot import keeps nested and quoted content in place.** This includes task blocks, description and list content, fenced blocks, attributes, reference keys, image alt punctuation, smart dashes and code span line breaks (#7386, #7378, #7380, #7382, #7384, #7387, #7390, #7395, #7398, #7403, #7404, #7438, #7445, #7450, #7452, #7462).
- **GFM and HTML import retain source information and repaired content.** Escaped reference titles, implied table nodes, adopted formatting, line block alignment, table alignment and round-trip losses are attributed to the right source; malformed table and fence inputs report their losses (#7365, #7368, #7372, #7379, #7381, #7385, #7388, #7392, #7396, #7419, #7422, #7430, #7451, #7453).
- **Markdown export reads back as the same tree** for literal exclamation marks before links, list breaks, URL backslashes, code-first items and nested stars (#7432, #7439).
- **Lint, CLI and the public API follow their declared contracts.** Lint rule settings are enum backed and per-rule pairs come from the spec; export loss codes work with `--allow-loss`; mapped host marks and partial link edits retain their metadata (#7361, #7427, #7429, #7468).
- Djot import requires parser 0.1.37, which fixes its input cases (#7417).
- **The last readiness cases pass** for the star before an escaped no-break space and Djot heading references (#7443).

### Improvements

- `carve merge --keep-layout` preserves the layout of the selected side (#7426). Tree builders cover the C2-T-082 shapes (#7431).
- HTML import can opt into alignment classes, and Word lists and Google Docs styled paste produce structured content (#7455, #7456, #7457, #7470).
- `carve COMMAND --help` explains every command and flag (#7402).
- Warm HTML render, generated HTML import, ProseMirror conversion, formatter read-back and writer resynchronization use fewer instructions (#7367, #7377, #7391, #7407, #7410, #7412, #7416, #7418, #7421, #7428, #7467).
- Resolution, HTML rendering, the inline scanner and engine-node metadata use smaller shared components without changing their public results (#7406, #7411, #7413, #7414, #7459).

## [0.2.1] - 2026-12-12

### Breaking

- `carve import` no longer refuses a file for a `field-unspellable` or `structure-unspellable` loss: it writes the nearest source, reports the loss on standard error and exits 0. Only a `writer-refused` loss still fails without `--strict-losses`; pipelines that relied on exit 1 pass `--strict-losses` (C2-T-034, markup-carve/carve#7524, #6895).
- Tree patches and the annotation sidecar are typed (#6881). `Json\PatchOperation::$value` is a `Json\PatchValue` (the value's JSON text) instead of a decoded `stdClass` or array, and construction refuses an operation without the members RFC 6902 requires. `Carve::applyPatch()` and `ReversibleTreePatch` take only `PatchOperation` objects; read a stored patch with `PatchOperationReader::fromJson()` or one entry with `PatchOperationReader::operationFromJson()`. `Carve::decodeTree()` and `Carve::validateTree()` take the sidecar as a `Json\AnnotationRanges` record; read stored JSON with `AnnotationRangesReader::fromJson()`; `AnnotationRanges::check()` is gone, as the reader and `validateTree()` check the sidecar. Migration: wrap a stored patch in `(new PatchOperationReader())->fromJson($json)`, build values with `new PatchValue(json_encode('text'))` or `new PatchValue('{"type":"text","value":"a"}')`, and replace `annotations: $array` with `annotations: (new AnnotationRangesReader())->fromJson($json)`.
- `Options` takes typed values only (#6882). `extensions` lists `ExtensionDefinition`s, bundles or `Extension\Name` cases; a standard extension name string such as `'carve.tabs'` is refused, so pass `Tabs::bundle()`, another bundle or `Name::Tabs`. `rules` maps rule ids to `RuleState`; a boolean is refused. `codeBlockRenderer` is a `CodeBlockRenderer`, and `Social::$resolveMention` and `$resolveTag` are `SocialResolver`s; a closure of the same shape is still accepted, but a social resolver now receives a `SocialRequest` (`kind`, `name`, `context`) instead of an array. `Social::$context` is a `JsonValue`, and `SocialContext` is removed: pass `new JsonValue('{"tenant":1}')`, or `new JsonValue('null')` for a present null. `labels`, `renderers` and `urlPolicy` no longer accept `null`, which PHP now refuses with a `TypeError` instead of an `OptionError`. The internal conversions `toInternal()`, `toInternalFor()`, `assertFor()`, `isUnselected()`, `toHtmlImportArray()`, `toDocumentImportArray()`, `toFormatArray()` and `toSelectedArray()` are gone from `Options`, and `Social::toArray()` is internal. See UPGRADING.md, step 1.
- Typed AST: every closed string field of the generated node and value classes is a backed enum from `MarkupCarve\Carve\Ast\Enum` (`Dir`, `TableAlign`, `CommentForm`, `RefForm`, `AdmonitionKind`, `TaskMark` and 22 more), named by a fixed map in the generator. Compare with the case (`$node->dir === Dir::Rtl`) or read `->value` for the old string; build nodes with the case (`new Comment(CommentForm::Block, ...)`). AST JSON keeps its strings.
- `TreeChange::$nodeType` and `TreeChangeSummary::nodeType()` are `?NodeType`, and `LocatedNode::$type` is a `NodeType`. Read `->value` for the old string.
- `Carve::NODE_TYPES` is removed; its lists are `NodeType::BLOCK` and `NodeType::INLINE`: `in_array(NodeType::Text, NodeType::INLINE, true)`. `Carve::SPEC_VERSION` is the version string instead of an array, and the pinned commit is `Carve::SPEC_COMMIT` (#7268).
- `Diagnostic::$code` and `SourcePatchDiagnostic::$code` are `RecordCode` values instead of strings. Compare `$d->code->known()` with a `DiagnosticCode` case, or read `$d->code->value` for the wire string (#7267).
- `ProseMirror\MappingEntry::declared()` and the `MappingEntry` constructor take a `Placement` case (`Placement::Inline` or `Placement::Block`) instead of a placement string, so an invalid placement fails when the entry is built (#7270).
- The `ListNodeMarkerBullet`, `ListNodeMarkerOrdered` and `MetadataValue*` constructors no longer take a `kind` argument, and their `withKind()` is removed. The `kind` property and the AST JSON are unchanged (#7269).
- `Node::nodeId()` is removed; read `$node->id`.
- `ProseMirrorToCarve::ignoredAttributes()` and `ProseMirrorTree::$ignoredAttributes` return `IgnoredAttribute` records (`path`, `nodeType`, `attribute`, `value`) instead of arrays; read `$entry->nodeType` and `$entry->value->json` instead of the former array keys (carve#8042, #7287).
- The ProseMirror bridges take the mapping table directly: `new ProseMirrorToCarve($mapping)` instead of `['mapping' => $mapping]`. Mapping values must be `MappingEntry` objects, and an unknown top-level key throws `CarveOptionError` when the bridge is built (#7224, #7235, #7253).
- `ProseMirror\ProseMirrorToCarve::carveTypeFor()` returns a `NodeType` case instead of a type string, and `proseMirrorNames()` maps to `NodeType` cases (carve#8042, #7287).
- Invalid public input that used to throw `InvalidArgumentException` now throws `CarveOptionError` with the argument name and path: an empty `RecordCode`, an invalid ProseMirror document or mapping, and a mismatched prior tree path in the editor session. Catch `CarveException` or `CarveOptionError` (#7284, #7290).
- The typed API replaces the 0.2.0 engine tree and option arrays (#6658). Every step is in UPGRADING.md and `docs/migration.md`:
  - `parse()`, `decodeTree()`, `applyPatch()` and the result records return a readonly `Ast\Node\Document`; change a tree with `with...()` copies and walk it with `NodeWalker` (#6664, #6672).
  - Option arrays and `Options::from()` are gone; the PHP-only switches move to `PhpRender` and `PhpImport` (#6664). The option value objects have no `toArray()`, and `StandardRenderer` has no `toLegacy()` (#7184).
  - Removed calls: `toHtml()`, `toJson()`, `importHtml()` (use `importDocument()`), `supportsIncrementalParagraphReuse()`, `selectIncludeRegion()` (now `includeRegion()`), `validateLayout()` (carve#7849, #6916), and `tryRenderHtmlStreaming()` with `StreamOutcome` (carve#7842, #6899).
  - Errors take the names, fields and reason enums of the spec error table: `InputError`, `OptionError`, `RenderError`, `TreeError`, `PatchError` and `LayoutError` gain the `Carve` prefix, and `$pointer` is `$path` (C2-T-080, #6909). The extension factories throw `CarveOptionError` (#7178).
  - `Diagnostic` fields are enums and a nullable `ByteRange`; diagnostics and result records serialize with `jsonSerialize()` instead of `toArray()` (#6905). `positionOf()`, `includeRegion()`, `tableGrid()`, `migrateTree()` and `diffTree()` return records (#6808).
  - The layout sidecar is a `Layout\Layout` record, and `write()` validates a stored one (#6916). Include resolvers take an `IncludeRequest` and return an `IncludeResponse` (#6812).
  - `EditorSession::update()` takes `Ast\EditorChange` records and returns an `Ast\EditorSnapshot`; the path-based identity sidecar is gone (#6823, #7141).
  - Trees are AST 3.0: node identity is the core `id` field, and `decodeTree()` refuses a 2.x tree; convert stored trees with `migrateTree()` or `carve migrate-ast` (#6842).
  - Extensions receive readonly nodes through `NodeRenderer`, `ClaimTransform`, `NodeExporter` and `ViewTransform`; `DocumentTransform::$run` is `$transform`; `Claim::copyNode()` is gone, and the `Claim::$sourceName` and `$divSource` closures are the methods `divName()` and `divSourceOf()`. The standard extensions register through their bundles: `Tabs::extensions()` is `Tabs::bundle(TabsMode)`, `Citations::MODES` is `CitationMode::cases()`, and their render and transform methods are internal. `RenderHost` loses `escapeText()`, `escapeAttribute()`, `isUrlAllowed()` and `label()`, and `attributes()` takes an `AttributeMode` (#7182). `SvgSanitizeOptions::fromArray()` is gone. Public extension parameters have concrete types (#7179).
  - Exporters and writers take a `Document` and `?Options`; ANSI colors are `new AnsiExporter(useColors: false)` (#6678).
  - The command line takes only the flags of the shared CLI catalog: `carve format` is `carve fmt`, and `--tree` is `carve ast` (C2-T-003, #6903).
- A `carve.spoiler` node holds its content in `children` instead of only in `fallback`; a host renderer that read `fallback` reads `children` (C2-X-064, carve#8009, #7164).
- `a <=> b` renders as text instead of ⇔; write `<==>` for the double arrow (carve#8096, #7353).
- Six `SmartPunctuationKind` cases name the long arrows in the tree: `LongRightwardsArrow`, `LongLeftwardsArrow`, `LongLeftRightArrow` and their `Double` forms, so a `match` over every kind needs the new cases (carve#8096, #7353).

### Fixes

- A list marker without the quote mark below a quoted list in a description or footnote stays a lazy line of the quoted item instead of ending the description or footnote (C2-B-020, #6648).
- Lint warns when a snippet contributes to a generated heading id; `carve fix` pins a safe id and updates its references (C2-N-097, #6641).
- Snippet lint also checks headings inside a paragraph or code block caption (C2-N-097, #7285).
- HTML import refuses unknown or retired options such as `maxDiagnostics` instead of silently ignoring them, so a misspelled option now fails; use `maxLosses` for the diagnostic cap. `alignmentClasses` is back as `PhpImport(alignmentClasses: ...)`. Djot import accepts `preserveHeadingIds`, ProseMirror JSON accepts encoding flags, the CLI omits invented coordinates on source-less trees, and Markdown import exposes abbreviation switches (#6635, #6666, #7231, #7234, #7236, #7237).

- JSON option values with the wrong root type are refused (#6632).
- A tab that crosses the list column no longer enters the value of a line-block comment (carve#8092, #7340).
- A description list with only a term closes before the next paragraph that starts with an opener, since a term takes no lazy line (C2-B-069, #6606, #7337).
- A footnote definition of an included file is no longer numbered as body content, and a decoded tree walks extension slots in their declared order (#7156, #7157, #7336).
- GFM import reads opt-in `superscript` pairs and resolves table note labels as carve-js does; Djot import places word attributes across punctuation, escapes, braces, emphasis and link text (#7323, #7325, #7327, #7343).
- Djot import reads list items, sublists, descriptions, quotes, tabs, code and raw fence columns as djot.js does (#6619, #6622, #6623, #6867, #6962, #6990, #7004, #7020, #7033, #7045, #7057, #7069, #7084, #7094, #7110, #7131).
- Djot import reads a tilde raw fence as a raw block, reports dropped document-level headings, keeps note definitions beside dropped blocks, keeps the first heading id across case variants, leaves note references out of image alt text, keeps authored note-call roles, and stays within the worker budget on nested input (#6660, #6662, #6670, #6858, #6859, #6978, #7314, #7317).
- GFM import decodes escaped reference backslashes once, keeps empty reference titles in nested content, and lifts comment runs from any paragraph of a list item (#6854, #6856, #7055).
- HTML import reports ignored section carriers, keeps definition-derived reference attributes through a round trip, ends a head or colgroup closed by text at that character, places implied elements at the token that caused them, and passes more of the shared import cases (#6665, #6676, #6679, #6701, #7101, #7326).
- Import never mistakes an authored comment for a raw HTML placeholder (#6792).
- A strict HTML or BBCode import refuses a loss that is not allowed (carve#7720, #6706). BBCode import keeps a block tag in a table cell as a block (#6969).
- An import of a ranged comment in a footnote no longer runs out of memory (#6720).
- The writer and `carve fmt` read back what they write in more places: code spans across links, backtick runs, code span closers, item text `+`, marker-line plus lines, escaped item markers, braced comment openers, hard breaks in table cells, brace groups and brace lines, a star inside strong text, closer chains, repeated paired text and multiline image reference labels (#6638, #6651, #6681, #6711, #6742, #6749, #6843, #6930, #6932, #6945, #6948, #6951, #6959, #6966, #6971, #6985, #7125, #7261, #7292, #7293, #7312, #7318, #7337, #7340).
- Supplied trees go through the same escape passes as parsed sources, so `write()` no longer adds escapes a parsed source would not get (#7228).
- Markdown export keeps line protection for a leading pipe and a lone plus in a list item, and keeps nested stars beside punctuation (carve#7459, #6652, #7232, #7266).
- A table section language the writer cannot spell is reported as a loss (#6667).
- Inline notes and the inline depth cap read as carve-js does: an unclosed note keeps bounding its delimiters, a later `^[` forms its note, and notes past the cap close where the capped reading closes them (C2-I-089, #6998, #7010, #7015, #7038, #7052, #7076).
- `renderDiff()` matches carve-js: it compares under C2-A-161, aligns item blocks, keeps group order and text columns, renders each fragment with only the definitions it names, marks whole inserted or deleted items block by block, writes no line for a block that renders nothing, and follows the profile form under `comment` and `minimal` (#7082, #7089, #7099, #7123, #7126, #7334).
- `summarizeTreeChanges()` pairs a node moved to another parent when parents are reordered, and `mergeTree()` reports a move across an insertion gap and a delete against a moved sibling as conflicts (#6778, #6811, #6820).
- Rendering keeps heading uses under filtered profiles, keeps heading ids that raw HTML names, names textless task checkboxes from their content, renders supplied table marks only where a neighbor can join, places table preservation head marks on the grid, and locates findings of snippet copies in the authored tree (#6640, #6644, #6673, #6740, #6775, #6830).
- An output attribute name may start with an underscore (carve#7855, #7315).
- A tree with errors under nested extension slots is refused in linear time (#6771).
- Lint reports one warning per unmatched quoted attribute candidate, finds empty brace blocks behind non-span hosts, checks reference links inside snippet definitions, ends an included file's line with its include sites, and ignores formed attribute blocks when pairing brackets (#6794, #6796, #6972, #6994, #7322).
- Arrows render only from the exact spellings `-->`, `<--`, `<-->`, `==>`, `<==` and `<==>` and their long forms `--->`, `<---`, `<--->`, `===>`, `<===` and `<===>` (⟶ ⟵ ⟷ ⟹ ⟸ ⟺), instead of splitting a run into a dash or sign and an arrow piece. `->`, `<-`, `=>`, `<->` and longer runs stay text, and `carve fmt` writes each arrow as typed (carve#8096, #7342, #7353).
- Comparison signs render only from an exact run: `!==`, `>>=`, `<<=`, `>=>`, `<=<` and `=>=` stay text instead of a sign beside a leftover character (carve#8098, #7353).
- Lint `deprecated-bare-highlight` and `carve fmt` no longer pair the `=` of `<=>`, `>=>`, `<=<` or `=>=` as a highlight mark, so `carve fmt` stops escaping it (carve#8109, #7355).
- HTML import diagnostics point at the tokens the HTML parser keeps: ignored table tags claim no implied nodes, bogus comments get ranges, implicitly closed elements stop at the token that closes them, whitespace reports the text that lost characters, and template contents and foreign content keep their own ranges (C2-M-081, #7113, #7114, #7115, #7116, #7117, #7118, #7316).
- The writer keeps a fence that ends a container open before a sibling line comment, so the comment stays in its container (#7348, #7350).
- The writer keeps a supplied code span whose line break comes before an ordered marker: the break becomes a space with a `field-unspellable` loss, where it used to refuse with `writer-refused` and drop the list (carve#7991, #7345).

### Improvements

- New calls: `Carve::mergeTree()`, `createSourcePatch()`, `applySourcePatch()`, `formatSourcePatch()` and `carve merge` (C2-T-065, #6680); `createReversibleTreePatch()`, `applyReversibleTreePatch()` and `summarizeTreeChanges()` (#6689); `assessTablePreservation()` and `renderWithTablePreservation()` (#6685); `smartTypographyTree()` (C2-T-061, #6791); `renderView()` (#6642), `renderDiff()` (#6647), `prepareLint()` (#6656) and `parse(..., positions: false)` (#6678).
- ProseMirror mapping entries declare `ignoredAttributes`; an ignored editor value is reported as an `IgnoredAttribute` record on the bridge and on `ProseMirrorTree`, and repeated marks on one text range are merged (carve#8042, #7287).
- A render in a fresh process loads far fewer classes: a plain 2 KiB document loads 10 source files instead of 120 (#7262).
- Render without diagnostics no longer builds the parse findings it discards (#7294, #7298).
- Import of Markdown, GFM, Djot and HTML no longer re-reads documents with fenced code and many links, and walks the GFM census without generators (#7295, #7299).
- A cold render of tables and of the conformance document costs less: the library table case runs at about 0.3 times the 0.2.0 instructions, and cold renders of footnotes, links, lists and included documents cost less too (#7297, #7304, #7305, #7306, #7307, #7310).
- ProseMirror `convert()` proves safe table and list output without a full read-back, so list documents convert at 0.2.0 cost (#7296, #7302, #7331, #7341).
- `CarveEngine` keeps validated options for repeated calls (#6678). `Diagnostic::knownCode()` gives the catalog case of a code (#6905).
- `carve lint --llms` writes a rule-grouped summary of the findings (C2-T-062), and `-h` and `-V` are `--help` and `--version` on every command (#6903).
- Reading a tree the caller built, which every export of a ProseMirror bridge tree or decoded AST does, is 1.5 to 1.8 times faster: a schema-driven fast path checks the common node shapes and falls back to the full schema check for the rest (#6649).
- BBCode import is back as a 0.2 importer (#6682).
- HTML render supports `idPrefix` (#6653), opt-in cross-reference display forms (#6643), semantic `q` spans with cite precedence (#6650) and the declared `carve.identity` host node ids (#6645).
- Lint gains rules for inline attributes and cross-line slashes (#6675), and its expressions come from the shared lint model (#6646).
- `renderDiff()` aligns long documents faster (#7068), inline note scanning skips a pass that cannot change anything (#7121), and `createEditorSession()` walks its slots from precompiled paths (#6724).
- Parsing short documents of plain blocks costs less: a document with no heading, definition, include, snippet or deferred inline syntax skips the resolution pass (#6891, #7335).
- Plain-text export of a read-only editor tree skips the resolve pass when no node needs it (#7349, #7351).

## [0.2.0] - 2026-12-04

carve-php 0.2.0 implements Carve 0.2 and replaces the 0.1 engine in the same package (#5249).

### Breaking

- Carve 0.2 replaces 0.1. The 0.2 engine moves to the package root: namespace `MarkupCarve\Carve2` becomes `MarkupCarve\Carve`, the entry class `Carve2` becomes `Carve`, and the program `carve2` becomes `carve`. See `docs/migration.md` (#5248).
- The 0.1 engine is removed: `CarveConverter`, its parser, AST nodes, renderers (HTML, Markdown, plain text, ANSI, Carve), extensions, lint, Markdown, Djot and BBCode importers, ProseMirror bridge and the 0.1 `carve` commands. Markdown, plain text and ANSI output return as 0.2 writers (#5248, #5249).

### Fixes

- `carve --version` prints the installed package version; 0.1.18 printed 0.1.17 (#6114).
- Parse glued div names, reject trailing hyphens and underscores in inline extension names, require a free colon before extensions, and consume their empty attribute blocks (carve#7271, #6425).
- Markdown and GFM import needs `league/commonmark` 2.10.10 or newer, which uses far less memory per inline candidate position and ends a GFM table at a row that starts another block, such as `> quote | text`. One paragraph of 100,000 `[` peaked at 107 MB on 2.10.7 and 41 MB on 2.10.11. Composer refuses older versions (#5615).
- The writer reads back what it writes in more places: escapes beside braces, pairs, rubies, code spans and link text, a written hard break, `+--` text, colon lines in a line block, include-shaped lines, wrapped attributed reference labels, and blocks below an attribute line (#6118, #6129, #6134, #6136, #6187, #6190, #6192, #6209, #6214, #6257, #6277, #6291, #6301, #6304, #6307, #6312, #6317, #6321, #6323, #6325, #6327, #6330, #6334, #6335).
- Parsing and resolving: a block snippet use takes no attribute line, the inline depth cap is decided at scan time, an unclosed note keeps its depth, unclosed block spans end before trailing blank lines, columns after a leading BOM are counted right, and degraded smart punctuation keeps its source while smart typography is off (carve#6896, #6117, #6128, #6169, #6215, #6216, #6292, #6322).
- `details` and the block spoiler use the title slot; an image without `src` stays an image; the img fence drops invalid XLink namespace declarations and `SvgSanitizer` removes foreign default-namespace children; supplied trees past the AST bounds are refused (#6165, #6203, #6206, #6210, #6212).
- Includes: nested include selection and the block image role work as in 0.1, and a CSV region keeps whole records (#6253, #6259).
- Extensions: both spoiler halves register under either catalog name, `colorSwatch` claims every `:color[value]`, an inline extension in a claimed fallback becomes its core span, and a transform whose fallback keeps a qualified extension node is refused (#6195, #6199, #6200, #6201).
- Lint matches carve-js on includes, comment labels, fence titles and tabs, caption shapes, footnotes through snippet copies, Unicode whitespace, closing heading hashes, CRLF ranges, nested anonymous divs, comments behind escaped brackets, quote fences, duplicate footnotes, table continuation cells and platform tokens (carve#6905, carve#6907, #6131, #6135, #6138, #6139, #6151, #6164, #6167, #6193, #6202, #6211, #6268, #6272, #6282).
- HTML import: complete byte ranges, foreign content, a bare `<picture>`, language and direction on empty inlines, endnotes without a list or nested in a section, NUL, task state, fallback span attributes, generated group names, published heading ids, flattened caption wrappers and multi-line math (#6161, #6170, #6204, #6213, #6247, #6248, #6250, #6261, #6263, #6273, #6279, #6283, #6286, #6311, #6342).
- GFM and Markdown import: leading thematic breaks, heading tabs, table cell links with a backslash or pipe, tasks, abbreviations, frontmatter, strike flanks, alerts, footnote definitions and calls, reference forms and titles, and autolinks follow 0.1 and carve-js (#6173, #6256, #6258, #6262, #6266, #6269, #6280, #6281, #6295, #6296, #6298, #6306).
- Djot import: unclosed code delimiters, comment spaces, reference definitions and labels, attribute groups, labeled fences, captions, footnotes and brackets before an incomplete attribute block; the parser call matches djot-php 0.1.36 (#6249, #6278, #6287, #6293, #6294, #6308, #6338).
- Exports: the derived-text budget, Markdown spellings, slugs, autolinks, titles, alignment, list tables, mention and tag links, terminal hard breaks, mark runs and their flanking, underscores, resolved languages and snippet heading ids follow carve-js (#6156, #6264, #6265, #6267, #6285, #6290, #6302, #6313, #6314, #6329, #6336).
- `carve render --strict` with a non-HTML target reports parse errors, and unreadable standard input is a clean error (#6185, #6251).
- HTML, GFM, Markdown and Djot import retain spellable references, endnotes, figures, tasks, source ranges, attributes and 0.1-compatible carriers (#6471, #6470, #6468, #6466, #6462, #6458, #6460, #6457, #6447, #6452, #6448, #6441, #6440, #6438, #6435, #6429, #6428, #6426, #6418, #6422, #6421, #6419, #6404, #6406, #6400, #6397, #6383, #6380, #6379, #6378, #6376, #6374, #6375, #6373, #6372, #6365, #6360, #6363, #6362, #6361, #6359, #6356, #6355, #6113, #6097).
- Markdown and plain-text exports preserve block gaps, link titles, alignment, code payloads, quote boundaries and list-table losses (#6467, #6424, #6415, #6410, #6403, #6402, #6391, #6385, #6377, #6357).
- The canonical writer preserves escapes, inline and table content, captions, marker choices and complete loss reports while reusing bounded repair work (#6473, #6469, #6459, #6454, #6453, #6444, #6434, #6433, #6414, #6412, #6369, #6367, #6366, #6364, #6358, #6354, #6112, #6109, #6107, #6104, #6101, #6098, #6094).
- `carve fmt` writes a block after a task item's term at the item column, so it reads back in the item (carve#6608, #6472).
- Migration and writer diagnostics identify the input path or value that lost information (#6413, #6411, #6381).
- Rendering and parsing retain extension labels, table-of-contents budgets, source-owned references and complex nested constructs (#6461, #6451, #6439, #6431, #6427, #6423, #6420, #6405, #6382, #6352).
- Command-line help and tree decoding reflect supported flags and declared extension data (#6353, #6111).
- Table cells keep trailing carriage returns, image fences retain safe SVG attributes, cross-line pairs and diagram titles round-trip (#6474, #6456, #6443, #6437, #6386, #6108).

- Import and writer paths bound repeated work on deep or large documents (#6477, #6486, #6488, #6527, #6590, #6599).
- Line-block import and rendering retain hard breaks, spaces, and accurate whitespace losses (#6479, #6483, #6494, #6510, #6511, #6516, #6517, #6531, #6612, #6620, #6621).
- Import and export preserve references, footnotes, tasks, tables, links, and escaped text (#6476, #6500, #6501, #6512, #6515, #6526, #6530, #6532, #6541, #6545, #6547, #6548, #6561, #6563, #6572, #6573, #6576, #6581, #6582, #6583, #6596, #6613, #6617).
- Djot import retains attributes, headings, references, loose lists, raw blocks, and hard breaks (#6490, #6493, #6505, #6536, #6543, #6586, #6595, #6607, #6609, #6616, #6618).
- HTML import retains image captions, language attributes, links, authored spaces, and line endings (#6521, #6522, #6560, #6568, #6588, #6591, #6614, #6615).
- Extensions and command line exports keep claimed captions, marked titles, heading references, and document scope (#6492, #6584, #6597, #6602, #6610).
- The canonical writer and import CLI keep escaped delimiters, captions, block boundaries, diagnostics, and source text (#6485, #6514, #6528, #6540, #6542, #6546, #6551, #6552).
- Rendering, lint, and command line behavior retain source positions, diagnostics, and supported flags (#6506, #6509, #6513, #6520, #6550, #6564, #6566).
- Djot import preserves caret paragraphs outside tables and escaped spaces in link destinations (#6627, #6630).

### Improvements

- `Extension\Name` is a string-backed enum of the extension configuration names the framework adapters accept, with `create()` building the extensions of a name from snake_case options. `Navigation::externalLinks()` takes `internalHosts`, whose links stay as written (#6184).
- A resolved reference link or image carries its definition's `tooltip` in the tree, next to `href` or `src` (C2-A-115, markup-carve/carve#6973, #6205). HTML output is unchanged.
- Markdown and GFM import keep dollar math literal unless `math` is on (`carve import --math`), as the 0.1 converter did (carve#7026, #6254, #6303).
- A GFM import returns one `import-assessment` entry per source construct, as the 0.1 fidelity report did (carve#7059, #6289).
- The Markdown, plain-text and ANSI exports take `profile` and `maxLosses`, and HTML import takes `maxDepth` again (#6255, #6284).
- `carve migrate-ast` and `Carve::migrateTree()` follow the carve-js tree migration and write canonical JSON (#6181, #6186).
- The command line matches carve-js on command flags, help, fix notes, import summaries and UTF-8 boundaries, and `render --from-ast` and `fmt --from-ast` check the required extensions of a tree (#6148, #6168, #6194, #6198).
- The ProseMirror bridge reads stock Tiptap mentions, the 0.1 inline nodes and text directly in a table cell, refuses a mapping onto a reserved name, and `convertWithDiagnostics()` returns the writer diagnostics (#6220, #6260, #6288).
- Custom smart-quote glyphs also apply to apostrophes, generated text and the exports, under every profile (#6274, #6276).
- `carve fmt` and `Carve::write()` take less time on long documents: block groups are planned once, repair passes are bounded, and read-backs are looked up instead of rescanned (#6052, #6102, #6115, #6120, #6121, #6122, #6133, #6166, #6189, #6299, #6310, #6341).

### Known issues

- `carve fmt` output, including where escapes go, can differ between engines and may change in any 0.2.x release; pin the exact version where CI runs `carve fmt --check` (markup-carve/carve#6579).
- A task item without text gets an unnamed checkbox (markup-carve/carve#6928).
- HTML import of deeply nested lists takes superlinear time before the depth limit refuses them (markup-carve/carve#7563).

## [0.1.18] - 2026-11-21

### Fixes

- HTML import and `carve fmt` write a `|` in table cell text with its backslash directly instead of searching for a shorter spelling. A table with pipes in many cells took seconds and grew faster than its row count; a 73-row table now converts in 0.6s instead of 6s. The written Carve drops escapes the search had left behind and renders the same (#5473).
- On PHP 8.2 and 8.3, HTML import keeps a processing instruction whose text holds `--` or ends in `-` (`<?a--b>`) as a `{% ?a--b %}` comment, the way the HTML5 path reads it. It used to depend on libxml: 2.9 dropped it and 2.15 kept it (#5473).
- `convert()` renders a list with a blank line before a nested list on the fast HTML path again, as fast as the tight shape; it had fallen back to the full parser (carve#6026).
- A fence after a closed `+`-attached fence keeps its blank lines and the lines after them as payload; only the attached fence ends at a line that misses its host. Documents that hit this nested every later container and, on carve-bench `large.crv`, needed 149 MB and wrote 1.64 MB of HTML; now 69 MB and 650 KB (#5215).

## [0.1.17] - 2026-11-12

The block reader now follows the spec model's ownership walk (rule A), the one attach rule for `+` and the refused brace run ruling. Markdown import follows CommonMark 0.31, and lint gains suppression comments and Markdown-habit rules.

### Breaking

- `CarveConverter::convert()` and `convertWithReport()` return HTML without the final newline. `render()` and streaming output keep it (#4050).
- `carve fmt` writes every thematic break as `***`; `thematic-break-spelling` hints at other spellings (#4516).
- Lint rule ids were merged or retired: `table-alignment-run-padding` and `table-cell-attribute-before-marker` report as `table-marker-run-padding` (#3976); `fence-delimiter-indentation` (#4446) and `raw-block-syntax` (#4454) are gone. Update suppressions and filters that name them.
- A `---` on the first line opens frontmatter that runs to the end of the file when no closer follows (carve#5016, #4571).
- A blank line between an item's lead and any direct child block (sublist, quote, fence, div, heading, table) loosens the list (carve#5015, #4577).
- A `::` term is one line; only a `: ` line in the same owner opens its description (#4491).
- A colon line that fails the opener test is paragraph text and leaves no state (carve#4863, #4492).
- A valid `%%%` opener always opens a comment span, ending at an exact-width closer, a line that misses its owner, or the end of its container (#4506).
- A lone `+` at a marker column, or as the whole content of a marker line, is a continuation marker; a refused one renders nothing and `continuation-marker-refused` reports it (#4328, #4582).
- A block attribute or comment run continues only on lines indented past its opening brace (#4585).
- Single-line invisible blocks are erased before layout, so they no longer split or loosen what is around them (carve#5012, #4587, #4618).
- A refused block-position brace run claims no lines: its opener is literal text and later lines read normally. A multi-line run inside a container takes no lazy lines (carve#5830, #5115, #5128).
- The HTML importer no longer reads `data-djot-*` carriers, and lint suppressions no longer accept the `a11y/heading-jump` alias; use `heading-level-skip` (carve#5735, #5068).
- `ProseMirrorRenderer` writes `carvePos` only when `withSourcePositions()` asks for it (#4946, #4949).

### Fixes

- Security: the ProseMirror bridge blanks link, image and reference destinations and authored attribute values whose scheme the HTML target denies (carve#6009, #5193).
- A paragraph after a repeated `+` footnote definition is no longer dropped (#4905).
- `+`-attached blocks follow the carve#5658 ruling A: how an attached fence, list, colon or line block ends, which owner keeps the next line, and when a `+` reaches its host (#4921, #4933, #4934, #4935, #4936, #4939, #4957, #4958, #4965, #4971, #4972, #4973, #4982, #4983, #4986, #4990, #4995, #4996, #4997, #5002, #5004, #5020, #5064, #5066, #5099).
- Notes and footnote definitions: a losing duplicate's `+` takes nothing and the winner keeps its block; later notes register at the authored column; a note resumes or closes at its body column after an attached block (#4907, #4908, #4912, #4917, #4923, #4931, #4937, #4938, #4943, #4952, #4963, #4966, #4992, #4994, #5003, #5011, #5013, #5058, #5059, #5062, #5094, #5132, #5137).
- Lists stay tight when only invisible lines, note bodies or comment-only paragraphs precede a blank, and region markers split lists (#4911, #4918, #4922, #4928, #5019, #5046, #5048, #5063, #5113).
- Refused brace runs keep their followers as paragraph text in items, notes, descriptions and quotes, including fence-shaped followers and marker-line runs (#4960, #4977, #4979, #4984, #4985, #4991, #4998, #5006, #5007, #5071, #5085, #5091, #5092, #5100, #5101, #5103, #5118, #5119).
- Attribute and comment brace runs on marker lines, in quotes and in lazy lines are measured from their written column, stay hidden when valid, and hold block-shaped lines inside them (#4959, #5055, #5067, #5082, #5083, #5084, #5087, #5095, #5102, #5104, #5105, #5108, #5110, #5116, #5117, #5121, #5123, #5130, #5133, #5140, #5141, #5142).
- Tabs inside nested frames are measured at frame-local columns, including tabbed fence payload and hosted notes (#4124, #5061, #5065, #5081, #5129, #5135, #5155, #5180).
- Open code spans keep wrapped brace runs and attribute lines, and end in captions at a later fence; captions keep lazy caret lines out and normalize unresolved paragraph indentation (#5014, #5017, #5021, #5039, #5052).
- Verse stanzas stay open after fence-shaped lines and pair only inside their quote; a lazy quote frame no longer leaks its prefix into paragraph text (#4932, #4954, #4956).
- A comment or definition before a `---` line no longer opens frontmatter (carve#5706, #5060).
- Inline and HTML output: titled admonitions render once, container titles flatten nested links and resolve footnotes, raw format names accept underscores, highlights and quotes close after atoms, semantic values with unsafe schemes are dropped, and raw footnote payload keeps its whitespace (#4927, #4930, #4945, #5025, #5033, #5034, #5036, #5037, #5038, #5040, #5041, #5042, #5043, #5044, #5047).
- Writers: typed-div classes survive `carve fmt`, a tight item's brace paragraph stays on the marker line, and empty Markdown footnote definitions carry no trailing space (#5054, #5056, #5136, #5138).
- `unclosed-code-fence` names the continuation marker that ends a fence (#5149), and a refused `+` on a losing footnote definition is reported as `continuation-marker-refused` (carve#5953, #5156).
- Source columns count code points, not bytes, so a multi-byte character before a glued attribute brace no longer refuses its continuation (carve#5984, #5176).
- An attribute name written in several cases renders once with the value of its last write, also after an AST round trip (carve#5982, #5171, #5175).
- A list in an item or description body starts at its owner's content column, and an indented description's span starts at its owner's content column (#5162, carve#5976, #5172, #5178, #5179).
- A `%%%` span or `%%` comment a refused `+` skipped stays with the line that follows it, in source order (#5177, #5182, #5183).
- AST spans of a list item, note or quote include a trailing multi-line comment run (#5150, #5159).
- A note's marker-line fence is read at the note's body column, so an indented run is payload (carve#6012, #5196).
- HTML import rebuilds a marked footnote reference's target anywhere in the document and reports authored attributes a rebuilt endnote cannot hold (#5069, #5070, #5079, #5080).
- Markdown import drops a destination whose scheme the HTML target denies, keeps the content, and reports each drop at its line as `attribute-dropped` (carve#6010, carve#6014, #5194, #5195, #5197, #5199).
- Markdown import reads a link reference definition that opens a list item, sits in a quote inside one, or wraps there, as cmark-gfm does (carve#6017, carve#6018, #5200, #5205).
- Comment spans and verse blocks retain their authored content and release following lines to the right container, including empty spans, quoted spans, and blanks (#4748, #4750, #4751, #4759, #4772, #4773, #4774, #4775, #4776, #4779, #4783, #4785, #4790, #4794, #4796, #4797, #4799, #4800, #4801, #4803, #4805, #4813, #4827, #4834, #4900).
- Attached quotes, colon blocks, and fences stay with their hosts through closers. Closed fences keep blank payload; unclosed ones end at their first blank. Refused continuations leave surrounding content in place (#4761, #4762, #4763, #4802, #4806, #4807, #4810, #4815, #4826, #4828, #4829, #4835, #4836, #4838, #4841, #4842, #4843, #4844, #4847, #4849, #4851, #4852, #4853, #4854, #4855, #4858, #4863, #4864, #4865, #4866, #4867, #4869, #4870, #4872, #4873, #4874, #4877, #4879, #4887, #4888, #4889, #4890, #4892, #4893, #4895, #4901).
- Lists, descriptions, notes, and quotes keep nested lines with their authored owner and end at the correct sibling or document boundary (#4757, #4769, #4778, #4780, #4795, #4804, #4812, #4816, #4817, #4818, #4819, #4821, #4823, #4825, #4833, #4861, #4875, #4878, #4891).
- Line blocks preserve authored spacing and columns, then end at the first blank or the end of their host (#4768, #4771, #4788, #4882, #4885, #4886).
- Description paragraph handling returns to the previous reading after an interim change was reverted (#4789, #4793).
- AST output omits invisible comment-only paragraphs, keeps numeric footnote labels, and assigns visible footnote heading ids in definition order (#4742, #4752, #4754, #4786).
- Lint reports one warning per overindented list opener, excludes child payload from colon closer checks, and respects table alignment and list ownership (#4746, #4755, #4758, #4760).
- Plain text, ANSI, and unresolved-reference output retain line and image fallback content (#4732, #4747, #4756).
- Attributed bracket spans use the shared inline nesting limit (#4744).
- Tables retain authored column metadata and place cell text after marker attributes (#4733, #4741).
- Recent container fixes keep nested descriptions, lists, fences, captions, and comment runs with their owner, including lazy lines, refused `+` markers, and erased lines (#4643, #4645, #4649, #4659, #4663, #4664, #4665, #4666, #4668, #4675, #4676, #4677, #4678, #4679, #4680, #4682, #4685, #4686, #4688, #4690, #4691, #4692, #4693, #4694, #4695, #4696, #4697, #4698, #4700, #4701, #4702, #4703, #4705, #4712).
- Authored AST spans now follow comments, definitions, line blocks, captions, and list markers through nested layouts (#4710, #4711, #4726).
- Markdown alert labels and references keep their literal or escaped form on import, export, and lint; table wraps precede verbatim joins (#4717, #4718, #4719, #4720, #4727).
- Djot import preserves the blank-line placement around nested lists and requires a closing parenthesis on parenthesized sublist markers (#4661, #4669, #4671).
- The writer keeps the separator after an erased line, and pads definition-shaped code lines in inline positions (#4706).
- Block ownership: lists, descriptions, notes, quotes, divs, line blocks and fences read their lines with the rule A walk and the spec model's `+` attach rule. This covers lazy lines, blank runs, comment spans below a container column, task items, tabs after markers and nested marker-line constructs (#3953, #3956, #3960, #3963, #3965, #3967, #3981, #3994, #3996, #3997, #3998, #4000, #4001, #4002, #4003, #4004, #4006, #4034, #4035, #4037, #4040, #4041, #4043, #4051, #4066, #4075, #4076, #4079, #4089, #4117, #4126, #4130, #4135, #4136, #4139, #4140, #4155, #4185, #4193, #4198, #4216, #4255, #4262, #4265, #4266, #4268, #4271, #4273, #4275, #4289, #4293, #4295, #4309, #4312, #4315, #4316, #4317, #4319, #4320, #4321, #4323, #4326, #4332, #4333, #4335, #4336, #4337, #4348, #4351, #4352, #4354, #4355, #4357, #4358, #4359, #4361, #4364, #4366, #4367, #4369, #4370, #4374, #4375, #4376, #4377, #4378, #4379, #4380, #4381, #4383, #4384, #4385, #4387, #4388, #4389, #4390, #4392, #4394, #4397, #4399, #4401, #4402, #4403, #4404, #4405, #4406, #4408, #4409, #4410, #4411, #4412, #4413, #4414, #4415, #4416, #4417, #4419, #4421, #4422, #4423, #4427, #4430, #4431, #4432, #4433, #4434, #4436, #4437, #4439, #4440, #4441, #4442, #4447, #4449, #4451, #4452, #4453, #4455, #4459, #4463, #4465, #4466, #4468, #4469, #4472, #4477, #4478, #4480, #4483, #4486, #4488, #4502, #4503, #4509, #4510, #4514, #4518, #4519, #4523, #4525, #4526, #4530, #4531, #4532, #4534, #4535, #4537, #4538, #4539, #4540, #4542, #4543, #4545, #4546, #4548, #4549, #4550, #4551, #4552, #4553, #4554, #4555, #4556, #4557, #4558, #4559, #4560, #4561, #4562, #4567, #4590, #4591, #4592, #4593, #4595, #4599, #4602, #4605, #4610, #4613, #4630).
- Inline pairing follows the inline rulings: guards count where they stand, an unclosed run takes the block, empty brace groups are characters, and braced comments are skipped in flank and smart-quote tests. Unicode word guards match whole characters (#3950, #3955, #3957, #3978, #4036, #4073, #4082, #4120, #4214, #4220, #4221, #4224, #4226, #4232, #4233, #4236, #4237, #4296, #4300, #4305, #4324, #4329, #4339, #4340, #4343, #4363, #4368, #4372, #4393, #4398, #4400, #4428, #4429, #4443, #4458, #4464, #4467, #4481, #4485).
- HTML output: authored footnote ids and class spellings are kept, attributes are written once whatever their case, an id that looks like a URL is kept, bidi controls are stripped from link and image fields, and a paragraph of only braced comments renders nothing; cross-references index headings only in visible footnotes (#3951, #4121, #4161, #4005, #4065, #4072, #4080, #4083, #4090, #4094, #4114, #4154, #4206, #4330, #4331, #4344, #4347, #4349, #4371, #4386, #4424, #4487).
- Block images keep their attribute line on the paragraph, and promotion moves no attributes (#4069, #4564).
- Tables: native `|=` header rows are written, also for spanned head rows; braced cell alignment is read; one `col` is written per `widths` entry; ingested default spans are normalized (#3962, #3980, #4183, #4346, #4365, #4391, #4444, #4524, #4580).
- Carve writer: verbatim values, item code and definition terms are refused where the reader would open a block; blank lines around nested fences, quotes, comments and sibling lists match the spec (#3969, #4009, #4304, #4334, #4338, #4435, #4460, #4479, #4484, #4520, #4544, #4603, #4604, #4625, #4633, #4634).
- `carve fmt` attaches a nested item's captioned quote, fence or image with `+` instead of a blank line, which loosened the list (#4641, #4644).
- A comment between a definition term and its description is the description's first child (carve#5167, #4639).
- Includes: invalid line ranges are reported after resolution and stay literal inline, warnings carry a known position, render losses name the included file, and malformed delimited includes stay code (#4084, #4096, #4240, #4247, #4290, #4341, #4342, #4350, #4373, #4425).
- Markdown import: CommonMark 0.31 info strings, labels, HTML blocks, raw HTML across quote and lazy lines, list items, emphasis run lengths, autolinks and the lines around tables (#4028, #4029, #4030, #4031, #4032, #4033, #4038, #4039, #4049, #4078, #4489, #4493, #4495, #4496, #4498, #4499, #4504, #4505, #4507, #4512, #4515, #4521, #4565, #4588, #4589, #4594, #4631, #4635).
- Markdown export escapes literal hyphen runs in table cells and reports render losses as the clause lists them (#3954, #4249, #4274).
- Djot import: continuation-line markers stay text, chain markers widen, and a loose list is marked above its first item (#3973, #4501, #4636).
- HTML import keeps terminal cell hard breaks and description lists apart; BBCode import reports removed styling wrappers (#3971, #3980, #4463).
- Lint positions follow the parsed inlines and references; authoring lint reads only visible source and Unicode openers (#3983, #4099, #4186, #4204, #4210, #4212, #4426, #4438, #4601, #4632).
- AST positions: list spans start at the owner content column and stay inside their lists; a node joined across an erased comment line omits `pos` (#4382, #4500, #4568, #4570, #4608).
- `carve --ast` on a file containing `{{` no longer crashes (#4614).
- Ownership checks stay bounded on long inputs (#4068, #4070, #4566).

### Improvements

- `ProseMirrorRenderer::register()` renders an application's own nodes, the counterpart of `ProseMirrorToCarve::register()` (#4947, #4950).
- `ProseMirrorToCarve` leaves Tiptap's `colwidth` out of Carve without reporting it in `droppedAttributes()`; the schema map lists it as editor layout (#4948, #4953).
- Lint reports a discarded own-line `+` as `refused-continuation-marker` (carve#5736, #5078).
- `carve lint` checks long lists in linear time (#5169, #5173).
- Comment-run and brace-opener scans run in linear time, and small documents do less per-line parse work (#5075, #5088, #5090, #5106, #5107, #5114, #5120, #5122, #5124, #5126, #5127, #5131).
- Rendering and ownership scans avoid repeated work on small documents, separated comments, and completed attached fences (#4743, #4777, #4846, #4897).
- Markdown fidelity reports assess list and paragraph constructs (#4731).
- The ownership walk, erasure pass, lint traversal, and loose-list writer avoid repeated work on common inputs (#4648, #4652, #4653, #4655, #4662, #4667, #4689).
- `carve trace <file>` and `DecisionTrace::records()` print the block decision trace as JSON lines (#4294).
- Lint suppression comments `%% carve-lint-disable`, `-enable`, `-disable-line` and `-disable-next-line`, plus `unused-link-reference-definition` (#4192).
- New lint rules: the authoring set (`table-shaped-paragraph`, `list-marker-without-blank-line`, `unclosed-inline-emphasis`, `empty-link-destination` and others), `html-comment-renders-as-text`, `setext-heading-underline`, `heading-closing-hashes`, `indented-code-block`, `block-opener-overindented`, `emphasis-marker-before-attributes` (#4111, #4205, #4482, #4490, #4528, #4529).
- `list-marker-below-content-column` reports same-kind siblings, and also a marker right after an item (#4446, #4632).
- Code fences with invalid metadata open with their language; `carve lint` suggests a raw opener only for a format the parser accepts (#4454, #4461).
- Table includes select records with `@rows` and columns; `include-lines-table-rows-hint` flags `@lines` on CSV/TSV (#4160).
- GitHub alert blockquotes import as admonitions (#4253, #4260, #4281, #4283).
- A Markdown HTML comment block imports as a Carve comment (#4482).
- The TOC reads headings from the final render document (#3985).
- Paired quotation marks are removed from automatic heading ids (#4090).
- The AST docs list every task state (#3937).

**Full Changelog**: https://github.com/markup-carve/carve-php/compare/0.1.16...0.1.17

## [0.1.16] - 2026-10-25

Task lists gain progress and blocked states. The parser and converters also follow recent container, table and destination rulings.

### Fixes

- Nested lazy continuation survives folded fences, and folded HTML container labels keep their text (#3926, #3924).
- HTML import bounds table spans; AST output represents unset table columns as objects; Markdown export keeps covered-column alignment and table captions resolve forward references (#3922, #3907, #3905, #3896).
- Tabs remain content in empty link destinations and line comments. Markdown destinations keep escaped and unmatched closing parentheses, and HTML anchors inside Markdown link labels flatten on import (#3928, #3929, #3911, #3899, #3901).
- The Carve writer picks literal backslash spelling by reparsing its output (#3912).
- HTML import reads a sole plain `pre` class as a code language and imports integral pixel image dimensions; Djot attributes and GitHub HTML footnotes survive import (#3902, #3900, #3897).
- Markdown conversion reports a dropped title on a fence without a language (#3931).

### Improvements

- Progress `[/]` and blocked `[!]` task markers round trip through AST JSON, HTML import and formatting. The AST schema documents `[_]` as an open alias (#3920).
- The ProseMirror schema map follows the current grammar package (#3906).

## [0.1.15] - 2026-10-24

carve-php 0.1.15 keeps imported Djot and Markdown closer to their source and corrects table layout, nested containers, and render-loss reports.

### Fixes

- Djot import preserves link targets, reference destinations, backslashes, literal symbols, quote direction, emphasis boundaries, heading IDs, and extension fences and titles (#3775, #3776, #3777, #3781, #3785, #3786, #3787, #3791, #3795, #3797, #3798, #3807, #3808, #3810, #3813, #3815, #3817, #3818, #3822, #3828, #3864).
- Djot footnotes reserve their IDs before headings receive matching suffixes (#3821).
- Markdown export escapes literal definition and term markers, keeps nested heading fences compact, and retains separator widths when table columns are edited (#3846, #3854, #3855, #3867, #3884).
- Tables retain left alignment on empty headers, read padded span markers, keep column defaults within resolved header rows, and report Markdown render losses from the schema (#3865, #3878, #3879, #3880, #3882, #3885, #3889).
- Nested lists, notes, quotes, and descriptions keep continuation markers, blank lines, wrapped attributes, and definition text with the owning block (#3762, #3799, #3806, #3809, #3830, #3829, #3845, #3847, #3849, #3852, #3869, #3888).
- Adjacent highlighted code blocks retain their whitespace (#3760).

### Improvements

- Cross-references to headings supplied by includes now resolve (#3824).

**Full Changelog**: https://github.com/markup-carve/carve-php/compare/0.1.14...0.1.15

## [0.1.14] - 2026-10-23

### Breaking
- `carve lint` prints `file:line:col rule — message`, as carve-js and carve-rs do; before, the message followed the rule id after one space. Update anything that parses lint output (#3562, #3559).
- Converter helper classes moved into `Converter\Markdown`, `Converter\Djot`, `Converter\Html` and `Converter\Bbcode` and dropped the format prefix (`Converter\MarkdownAssessment` is now `Converter\Markdown\Assessment`); the three Djot traits moved with them. Update `use` statements that named them (#3747).
- Subclass extension points changed. Protected `MarkdownToCarve` helpers and properties moved into import stages or became private, protected `BlockParser` members were removed (subclassing it is outside the extension contract), `TableParser::mergeCellContents()` and `openCodeSpanDelimiter()` overrides no longer steer continuation rows, and `HtmlRenderer::holdsANote()` is called only at the document root. Use the public converter methods or an extension instead (#3740, #3748, #3750, #3666, #3669).
- Overridable methods gained parameters, so an override must declare them: `CarveConverter::toCarve()` takes `$alignTables`, `CarveRenderer::renderBlocks()` takes `$item`, `BbcodeToCarve::formatAttribution()` takes `$droppedFields`, and `IncludeExpander::regionRange()` is static and takes `$code` (#3546, #3555, #3545, #3544).

### Fixes
- A quote opened on an item's marker line starts its AST span at its `>` when its `+` nests a quote follower, and the follower nests three deep inside a host quote too (`> - > > +` / `> > q`) (#3756, #3754, markup-carve/carve#3421).
- An unclosed fence attached by a list `+` takes the rest of its container when no blank line or closer follows (`  - +` / ```` ``` ```` / `- x`), and otherwise ends at a sibling item (#3753, markup-carve/carve#3421).
- An unclosed fence attached by a `+` keeps a quote-shaped payload line (`- > +` / ```` ``` ```` / `> x`) instead of dropping it into a new quote (#3752, markup-carve/carve#3421).
- A quote `+` attaches an attribute-led or unclosed-fence follower whole, a stacked list `+` refuses a follower left of its innermost content column, a hosted stacked quote `+` attaches after a sibling item's lazy line, and a wrapped attribute folds below the column, loosens a list after a blank and ends the outer item from a nested item (#3751, markup-carve/carve#3421).
- A wrapped block attribute below a container reads like its one-line form, a stacked quote `+` takes a follower only at column 0, its line's column or the owning quote's column (any non-list block at column 0 inside a host quote), and lint reports a document-level `+` before a block (#3749, markup-carve/carve#3421).
- Lint no longer reports `continuation-marker-refused` for a stacked `- > +` whose block starts at the column of an opener on that line, which the parser already attaches (#3731; markup-carve/carve#3421).
- A quote-prefixed `+` needs one space after each `>`: `>+`, `>>+` and `>> +` read as text, and a `> +` attaches a following quote to the item, description, note or inner quote at its column (#3725; markup-carve/carve#3421).
- Borrowed HTML keeps Unicode letters and inline markup after inactive extensions register. Autolink fallbacks, link-label parentheses and brackets, angle destinations, bare URLs, paragraph links with pipes, and fixed smart symbols now keep their intended text (#3579, #3581, #3584, #3608, #3612, #3628, #3699).
- Continuation markers and refused `+` lines follow their list or quote column, including relative column zero, open fences and blank followers. Lint reports refusals and the ordered-list and below-content-column traps at the authored column (#3592, #3594, #3596, #3602, #3613, #3624, #3659, #3675, #3678, #3680, #3691).
- Nested marker-line fences keep the right blank payload and end at the right owner. Unterminated tilde runs, quoted tight-list fences and folded fence paragraphs now leave later list blocks and tightness in the correct state (#3582, #3595, #3622, #3626, #3665, #3668, #3671, #3692, #3695).
- List tightness follows parsed blank boundaries. A blank at a nested list's content column loosens that list without loosening its parent (#3702, #3704).
- Description bodies, footnotes and nested lists release or retain lines at their authored columns. This covers a list after a description, quoted definitions, tab-indented lists, folded description terms, bare Markdown markers and a below-column separator (#3644, #3645, #3646, #3647, #3650, #3651, #3652, #3667).
- Markdown migration keeps destination spelling, trailing spaces and line endings, bounds quoted setext work to its item, and writes nested imports in canonical Carve. The writer keeps its conservative spelling past the nesting cap (#3597, #3615, #3618, #3627, #3640, #3662, #3663, #3670, #3684).
- Nested admonition titles start at their authored AST position, and code or raw block spans include literal interior payload newlines (#3673, #3697).
- An unterminated nested fence above an indented `+` ends its code block span, and its inner list, after the payload instead of on the separating blank line (#3718).
- A block attribute line, reference definition or footnote definition below a refused nested `+` closes the paragraph the `+` folded into instead of folding as text, so `{.c}` reaches the next block, also when the `+` paragraph ends at an invisible line (#3730; markup-carve/carve#3420).
- Unclosed fences, definitions, quotes, and footnotes now stay in their owning list or container. List tightness and caption gaps follow the authored lines (#3538, #3543, #3566, #3567, #3574, markup-carve/carve#3364).
- A caption after a `+`-attached code, raw or figure-group fence stays with that fence, and a fence-looking line folded into a child item's paragraph no longer keeps the list tight. An unterminated fence on a nested list marker line keeps the blank lines below it (#3576, #3578, #3573, markup-carve/carve#3369, markup-carve/carve#3370).
- Region markers stay beside their content through `fmt`, and definitions remain inside selected regions (#3555, #3556, #3564, markup-carve/carve#3330, markup-carve/carve#3350).
- In a Carve include, only `%% #region` selects a region; a leading BOM no longer hides a marker. A repeated include option and a line range starting past the last line are the `include-duplicate-option` and `include-lines-out-of-range` warnings (#3544, #3563, markup-carve/carve#3326, markup-carve/carve#3348, markup-carve/carve#3349, markup-carve/carve#3351).
- Code includes keep their blank final line and correct source span; `{table}` on a CSV or TSV code include produces a table (#3548, #3568, markup-carve/carve#3335, markup-carve/carve#3358, markup-carve/carve#3359).
- `fmt` no longer duplicates a code fence's title attribute as its header (#3554).
- Markdown migration keeps a destination's brackets and non-ASCII characters as written, assesses standalone images correctly, and resolves case-only heading fragments with a fixup report (#3547, #3552, #3571, #3572, #3577, markup-carve/carve#3323, markup-carve/carve#3372, markup-carve/carve#3373, markup-carve/carve#3378).
- BBCode migration reads quote attribution fields consistently and reports dropped fields as `bbcode-quote-field-dropped` (#3542, #3545, #3569, markup-carve/carve#3341, markup-carve/carve#3357).
- `carve --help` documents `lint --include-root` (#3560).
- Lint reports a first-block `+` in a footnote or description that nothing below can attach: the end of the input, a blank line, or an indented line (#3719; markup-carve/carve#3519).
- Lint reports a first-block `+` in a footnote or description that is refused because a column-0 list follows it, with the reason `a list` (#3715; markup-carve/carve#3482).
- A blank line before a `+` that continues a sub-list opened on its parent's marker line (`- - item`) now loosens the outer list in the AST, as the indented spelling already did. HTML is unchanged (#3717).
- `list-item-block-overindented` no longer fires on a block placed at the content column of a description inside a list item (#3722).
- A `> +` on its own line in a list item or description, or a `- > +` on the marker line, attaches the block at its own column to that quote, at any item depth (#3732; markup-carve/carve#3421).
- Lint reports a quoted `+` followed by a list item at its column in the same quote (`> > +` / `> > - s`) as `continuation-marker-refused`; the `+` stays text (#3733; markup-carve/carve#3421).
- A wrapped block attribute (`{.c` / `}`) below an item, quote or refused nested `+` paragraph closes it and reaches the next block, as the one-line `{.c}` does; it no longer folds as text or loses its class, also below an item whose last block is a nested list (#3737, #3741; markup-carve/carve#3421).
- A `> +` below a quote opened on a description's first line (`: > > q`) or on an item's marker line inside a quote (`> - > > q`) attaches its follower like the top-level twin `> > q` / `> +` / `> > r`, instead of folding into one paragraph (#3743; markup-carve/carve#3528).
- A first-block `> +` in a list item no longer pulls a list item at the quote's column (`- > +` / `  - b`): the first-block form takes only non-list blocks, so the `+` stays text, the list line folds into it, and lint reports the `+` (#3736; markup-carve/carve#3421).
- Lint reports a `+` below a stacked item's fence left of the fence's content column (``- - ``` `` / `  +`), and a quoted `+` past the quote's content column that no container claims (`> q` / `>   +`) (#3744; markup-carve/carve#3421, markup-carve/carve#3531).
- A one-line block attribute (`{.c}`) at column 0 below an item whose last block is a nested list ends the list and reaches the next block; it was dropped (#3745; closes #3742).
- Lint says what a refused first-block `+` leaves behind (an empty item or description, an indented follower placed by the column rules, or text in a note or quote) and reports a refused first-block `> +` (#3721; markup-carve/carve#3524).

### Improvements
- Lint warns on a `:` or `::` below the column of the definition list it would continue with `description-separator-below-content-column`, including a definition list opened on a list item's marker line (#3714, #3716).
- `carve fmt --align-tables` aligns table columns by display width; the PHP formatter and converter expose the option (#3546).
- Includes can insert a whole file or selected region as a code block (#3544).
- `carve lint` checks included content when given an include root and reports near misses for consumed `table` and `loose` keys. In PHP, `DocumentLinter` runs every default lint pass in one call and `IncludeLinter` adds include expansion (#3557, #3561, markup-carve/carve#3339, markup-carve/carve#3340).

### Performance
- Plain loose bullet lists at the document root now build directly as AST nodes, reducing parse and conversion time without changing output (#3710).
- Single-line top-level quotes parse with less work, and plain loose bullet lists render straight from their AST nodes, without changing output (#3723, #3726).
- Tight lists whose items start with emphasis or a code span build on the fast AST path, and tight bullet lists with plain strong spans render directly, without changing output (#3729, #3739).
- Plain ASCII link destinations, list-item leads, footnote bodies, quoted footnote openers, borrowed HTML and AST HTML rendering avoid repeated scans. Wrapped bullet and ordered lists and escaped AST sources take bounded work (#3598, #3603, #3621, #3629, #3630, #3649, #3681, #3685, #3693, #3698, #3701; ee152759).
- Runs with many include candidates now advance the source cursor instead of rescanning earlier text (#3565).

### Internal
- Block-parser finalization, list looseness, list body rebasing, parser hooks and Markdown conversion's moved-definition pass were split into smaller passes. List items, descriptions and footnotes now share one indentation admission loop. These changes keep the same output (#3664, #3666, #3669, #3705, #3707, #3708).

## [0.1.13] - 2026-10-15

### Breaking
- Empty link destinations are real links: `[text]()` and `![alt]()` parse as a link and an image with an empty URL, and a bare `[r]:` line is an empty reference definition. Escape the opening bracket to keep such text literal (#3448, #3472, markup-carve/carve#2878).
- AST JSON carries contract version `1.2`. It adds `resolved: true` on a link or image reference that resolves to an empty definition, an optional root `astVersion` that `carve --json` writes, and `comment.form` (`block`, `line` or `braced`) on comments. Readers of contract 1.1, including 0.1.12, refuse trees written by this release (#3502, markup-carve/carve#3261).
- Markdown, plain text and ANSI output report `table-span-flattened` for each merged table cell, and Markdown reports `table-header-row-demoted`, `table-header-row-hoisted` and `table-header-cell-demoted` for the header rows and cells it rewrites. A `--strict-losses` run over such tables now fails; allow the codes with `--allow-loss` where that is acceptable (#3456, #3473).

### Fixes
- CSV and TSV fenced tables now parse and render, keep each written record on one row, and carry source positions for rows, cells and text. Empty records have no invented spans (#3529, #3533, #3535, #3536, #3537, markup-carve/carve#3239).
- Plain text output writes list continuation blocks at the item content column (#3532).
- AST and formatter output agree for blocks inside description bodies (#3530).
- An autolink, a cross-reference or a comment is atomic to every outside delimiter: a `]` inside one no longer closes a label opened before it, a `~>` inside one ends no substitution, and a braced, editorial or bare `/` closer inside one closes nothing, so `[a <https://x]> b](u)` is one link (#3437, #3443, #3462, #3475, #3481, markup-carve/carve#3204, markup-carve/carve#3244).
- An emphasis, braced or editorial delimiter followed by a combining mark, spacing mark, variation selector or zero-width joiner stays literal text, and the Carve writer keeps it literal (#3464, #3466, #3467, #3470, markup-carve/carve#3209).
- Inside an unclosed code fence in a `:::` container, only the innermost container's own closer ends the fence, also after a quote or item holding only a comment, including a comment in a quoted item. A colon line of another width used to open a nested container and turn the rest of the document into code (#3453, #3479, #3507, markup-carve/carve#3201).
- An unclosed code fence after a block attribute line, table row or reference definition in a container, including one inside a quote or item, ends at that container's closer instead of running to the end of the document (#3496, #3505, #3503, #3504, #3509, #3508).
- Inside a container, under a plain paragraph, a list-item line containing a comment or attribute stays paragraph text, so a following unclosed fence is also paragraph text (#3501, #3500).
- A definition or attribute line in a nested item, or a footnote definition in a quote, ends the paragraph there so a following line outside the item or quote starts a document paragraph (#3513, #3510, #3511).
- Description lists and footnotes keep list-looking text in an open body paragraph, then recognize later definitions, headings and attributes at their written columns. A list marker still ends an open term (#3516, #3517, closes #3515).
- Description bodies keep headings, rules, table rows, quote markers and captions below the body column as paragraph text; nested lists and quoted descriptions retain their correct boundaries in rendered output and Carve source (#3517, #3519, #3521, #3522, #3526).
- Marker-line and nested footnotes retain their own headings, block openers and child lists, including after comments, definitions or attributes. A `>` that misses a quoted footnote's quote column becomes document text (#3517, #3519, #3520, #3525, #3526, #3527, #3528).
- Comments and matched comment fences keep a following unclosed code fence in the item or description that remains open; sibling items and lines outside that container render separately. A caption folded after a description quote no longer leaks an internal marker into the figcaption (#3517, #3520, #3526, #3527, #3528).
- Attribute lines attach to following code fences inside items and nested containers, including when tabs and spaces differ, and stay with the block at their written column (#3517, #3524, #3526, #3527).
- HTML import records the form of block and braced comments in AST JSON, and consecutive or nested footnote headings stay in their definitions when written back (#3519).
- Canonical Carve output leaves list-looking lines inside an ordinary paragraph's code span without extra spaces (#3512).
- `WikilinksExtension` no longer closes `[[` at an escaped `\]]`, keeps `[[   ]]` literal, accepts empty display text or a single `]` in it, and gives a page named `0` its own link text (#3432, #3451).
- An escaped include directive (`\{{ path }}`) stays literal: `IncludeExpander` no longer expands it, and the Carve writer no longer turns `{{ \{{ path }}` into a live directive (#3436).
- Plain text and ANSI write a definition with an empty or blanked destination as the bare `[label]:`, without a trailing space, title or attributes (#3465).
- The Carve writer refuses a list nested past the nesting cap with `SourceUnspellableException` instead of searching for over a minute and returning source that reads back differently (#3444).
- `carve merge` treats a rewrapped paragraph as unchanged, and a line break after a link or emphasis still counts as a space (#3459, #3469).
- Markdown import reads quoted definitions whose title wraps and angle destinations holding an escaped bracket, resolves a bare head through a later complex definition, and keeps a bare `[label]:` that CommonMark reads as text literal (#3462, #3463, #3477, #3483, #3486).
- Markdown output keeps an autolink in its angle form when it reads back the same (#3434).
- Markdown and HTML import keep an unresolved cross-reference `</#id>` atomic instead of escaping its `#`, so the markup around it pairs as it did in the source (#3497).
- An escaped cross-reference spelling `\</#id>` stays literal text; its `#id` tail no longer renders as a tag (#3498).
- Markdown, Djot, BBCode and HTML import replace ill-formed UTF-8 with U+FFFD, one per maximal subpart, instead of writing the bytes into the Carve output or, for HTML on PHP 8.2, dropping them (#3494, markup-carve/carve#3212).
- Djot import keeps definition lists intact: empty root definitions, definitions in quotes and list items, block interruptions in terms, literal markers, container ownership and tight descriptions (#3439, #3445, #3447, #3449, #3455).
- Djot import keeps image alternatives and references across multiline labels, deletion spans, quotes and Unicode text, reports image-alt losses after discarded markup, and no longer rewrites reference URL data such as `![a![b](x)](y)` as nested images (#3433, #3442, #3450, #3458, #3461).
- Djot import keeps empty nested task items and representable DIV classes, reads `::: note` as a generic div with class `note`, and an unresolved reference holding NUL no longer selects a sanitized heading (#3424, #3428, #3431, #3460).

### Improvements
- `IncludeExpander` accepts `@region:name` in an include directive to select lines between matching `// #region name` and `// #endregion name` or `#region` and `#endregion` markers. Invalid selections stay literal and report `include-region-invalid` (#3518).
- `carve migrate --from markdown --directory SOURCE --output TARGET` converts a Markdown folder recursively, copies regular assets with their permissions and writes `migration-report.json`. It rewrites local links to converted files when the target and fragment resolve, lists unresolved ones for review, skips symlinks, refuses an existing target, two inputs that map to one output and an entry swapped during the run, and replaces ill-formed bytes (#3478, #3489, #3493, #3494, #3495).
- The BBCode importer reads forum quote attributions: quoted names, phpBB `post_id` and Unix `time`, and vBulletin `name;id` (#3457).
- The vendored ProseMirror schema map follows carve-grammars `264bdf5`, including table row continuation lines, cover markers and the combined bold-italic flag (#3438).

### Performance
- A paragraph holding many cross-references parses in linear time (#3440).
- Include directive candidates are looked up from an index built once per inline run, so a run with many `{{` candidates scans in linear time in `IncludeExpander` and the Carve writer (#3441).
- Djot image chains with plain, quoted or Unicode labels convert without reparsing each nested label (#3452, #3458).
- Deeply nested lists and block quotes parse with lower peak memory (#3485, #3487).

## [0.1.12] - 2026-10-14

### Breaking
- Markdown import reads `*[TERM]: expansion` as an abbreviation definition by default, and an `<abbr>` whose title matches the defined expansion imports as the plain term. Pass `convertAbbreviations: false` to keep the old literal reading (#3327).
- HTML import reads a line block only from its `data-carve-line-block` carrier, so a bare `<div class="line-block">` now imports as the `::: line-block` admonition. Roundtrip export carries a bare div, a line block and a substitution (#3324, #3334).
- `HtmlToCarve` loses the `trustedRoundTrip` parameter and the stored-source import path. No extension writes `data-carve-src`, and an incoming `data-carve-src` or `data-djot-src` is consumed in every mode and never re-emitted. Code groups, callouts, mermaid and tabs import from their own HTML (#3145, #3164, #3181, #3202, #3208).
- One roundtrip export option covers HTML and Markdown: `MarkdownRenderer::setRoundTripMode()`, `CarveConverter(roundTripMode: true)` and `carve --roundtrip` for `--html` or `--markdown` (#3145).
- Roundtrip carriers are spelled `data-carve-*` instead of `data-djot-*`; import still reads the old spelling. Every import mode consumes them, a carrier leads the authored attributes and wins a name collision, and the displaced attribute is reported (#3081, #3082, #3083, #3086, #3215, #3218).
- AST JSON publishes `delim` only for `)` and `bulletChar` only for `*`. An ordered list with `)` renders `data-delim=")"`, and ordered lists no longer write `data-marker` (#2986, #3008, #3086).
- Image alt text resolves ASCII punctuation escapes, including `\|` in tables, so a literal backslash before punctuation must be doubled. Writers keep the decoded value, and the image-alt pipe degradation warning is gone (#2951, markup-carve/carve#2782).
- A quoted include path decodes a backslash before ASCII punctuation to that character and keeps any other backslash as path text. It used to run through `stripcslashes()`, so `"notes\new.crv"` looked for a name holding a newline (#2948, #2949, #2954, markup-carve/carve#2778).
- The include rename warning's rule id is `include-id-rename` (was `include-heading-id-rename`), and its constant is `IncludeExpander::RULE_ID_RENAME` (markup-carve/carve#2772).

### Fixes
- The Carve writer refuses a thematic break in a table cell at any depth instead of writing an empty cell (#3350).
- A fence closer below its authored base is measured after the line's available prefix: a matching run closes the fence and a shorter run stays payload (#3343).
- Plain text blanks a denied destination in an unused link definition and reports one `destination-denied` loss (#3348).
- A bare `---` block becomes front matter only when it has the shape of a mapping; a typed opener always opens front matter. The importer writes the canonical opener and closer (#2973, #2974, #2976, #2983, #2987, #3005).
- Smart quotes decide direction from more than the preceding character, and a quote after a line break opens (#2991, #3056, #3068).
- A raw HTML block escaped by safe mode renders as a code block in its format. A raw fence ending at EOF keeps its termination in `raw_block.content` (#2975, #3109).
- A row with opening and closing pipes is a table row even when all its cells are blank, and `|< |` is an empty left-aligned cell (#3325, #3333).
- Table spans follow the T5 walk: a span never covers another cell, and continuation text joins the cell the walk resolves within the source row width (#3290, #3299, #3309, #3321, #3328, #3339).
- Continuation text on a blocked `^` or `<` is that cell's content and the marker keeps its span, so `fmt` returns such tables unchanged. The Carve writer puts each part back in its authored column and no longer repeats a span cell's attributes before its moved text (#3359, #3371, #3413).
- An indented `+ |` line after a table stays paragraph text; a continuation starts in the table's first column (#3382).
- A head-row alignment marker overrides the delimiter colon for its column, and inherited head-row alignment survives ProseMirror and AST round trips (#3252, #3385).
- A below-column line continues a paragraph only when one is open at the deepest frame; otherwise it closes the list (#3073, #3099, #3211, #3213, #3216, #3230, #3234).
- `> +` and `[^a]: +` open a first-block form when a flush-left block follows (#3318, #3324).
- An empty quote takes no caption (#3092, #3101).
- An unattached caret line stays in an open list paragraph and ends a definition term. Indented lazy lines stay in an attached quote, and a flush-left line fills an indented empty list item (#3368).
- Notes keep their nested lists and fences, and nested list, quote, note, comment, fence and table content keeps its owner in small inputs (#3252, #3387).
- Formatted Carve stays parseable without changing the document or leaking internal sentinels (#3387).
- Figure groups skip invisible children in their layout (#3368).
- Source spans place nested fenced code at its opening fence, a line block hard break on its physical line inside a list, a table row on its own line when a later continuation joins it, and a footnote body after the definition marker (#3381, #3393, #3409).
- Djot import keeps delimiter scopes, escaped spans, braced openers and forced closers as Djot reads them, without regex stack limits (#2979, #2981, #2988, #2999, #3020, #3021, #3030, #3052).
- Djot import preserves attribute values, invalid and empty attribute groups, attribute ownership across blank and list boundaries, and footnote definition attributes (#3001, #3006, #3013, #3040, #3091, #3313).
- Djot import preserves block ownership, table boundaries and captions, empty footnotes, autolink brackets, image quote text and opaque labels, and writes Carve that reads back the same way (#2967, #3034, #3042, #3045, #3055, #3062, #3089, #3274, #3342).
- Djot import derives image reference keys from child text as Djot does, keeps escaped punctuation in nested image labels, and keeps source NUL characters distinct in link, image and heading reference keys (#3355, #3383, #3386, #3389, #3403, #3405, #3415).
- Djot import reads compact and tab-separated DIV openers and tab-separated task markers, escapes checkbox markers Djot does not read as tasks, keeps empty task checkboxes and tight lists, and puts a leading DIV opener in a definition body (#3388, #3399, #3416, #3420, #3421).
- Djot import reports raw formats containing U+0085, multiline code spans holding a container opener, and blank lines left in an image alternative, which Carve cannot spell (#3355, #3402, #3410).
- Djot import keeps opaque content opaque: autolink labels, fence code and owners, literal reference definitions, and URL IPv6 brackets, raw backslashes and email priority (#2962).
- An escaped pipe keeps its table cell boundary across Djot import and Markdown export, and two entity-bearing footnote ids no longer merge (#2959).
- Markdown import separates front matter from its body and writes block separators, colliding breaks and percent runs as the writer does, so `carve fmt --check` accepts the output (#2977, #2982, #2993, #2997, #3054, #3061).
- Markdown import drops blank table rows Carve cannot spell without losing their list and quote containers, and reads back underline and other inline HTML (#3015, #3016).
- Markdown import preserves HTML code payloads, links across code boundaries, quoted list fences, GFM bare autolinks, destination escapes, reference definition containers and URL labels, and imports spellable HTML code as code (#3047, #3065, #3088, #3097, #3156, #3184, #3196, #3333).
- Markdown import follows the native destination rules, keeps entity reference labels distinct, and keeps a footnote after bracketed text (#3399).
- Markdown table cells hold their boundary across an escaped trailing pipe, a literal backtick or backslash, a quoted table, a pipe-bearing reference label, an HTTP(S) or email autolink and an image title; an unresolved reference stays literal (#2943, #2945, #2953).
- A GFM table whose header starts on a quoted list item marker stays a table, indented at the item's content column through nested lists, quotes and ordered markers of changing width (#2947).
- An imported table footnote keeps its identity under a collision-free label, and a blank line resets the table context (#2956).
- Markdown export preserves link and image titles, label brackets, hard breaks, code-span whitespace, nested emphasis, literal image alt text, multi-block footnotes, tight lists around styled sublists, callback output and GitHub heading anchors. Backtick headers get a tilde fence (#2968, #2969, #3017, #3029, #3039, #3043, #3104, #3105, #3155, #3163, #3316).
- Markdown export writes attributes on inline HTML fallbacks and keeps a CriticMarkup deletion apart from a classed strike (#3014, #3027, #3148).
- Markdown export keeps tight items tight before a thematic break after a nested list and after a closed code fence, and spells a break `***` where `---` would underline a paragraph (#3393, #3396, #3401).
- Markdown, plain text and ANSI output write link definitions at their source positions, including around includes, and omit definitions whose only use is a nested reference link. ANSI blanks a denied destination, and Markdown writes `<>` for an empty or blocked destination (#3396, #3401, #3411).
- ANSI table headers match carve-js when a row mixes header cells and span markers. ANSI output dims unused link definitions, and a definition used only inside link text counts as unused (#3289, #3411).
- An editorial comment keeps its boundary on the Markdown target as a `critic-comment` span with escaped content. Plain text and ANSI output is unchanged, and each comment reports one render loss (#2964, markup-carve/carve#2791).
- HTML import keeps nested formatting across span scopes, code-block and code-span text, footnote carrier labels, and image reference fields, and reports the markup it discards (#2992, #3011, #3024, #3103, #3114, #3118, #3150, #3158).
- Formatting reaches a fixed point for escaped braced closers, quoted attributes, cross-reference targets, reference brackets, adjacent verbatim spans, multiline verbatim payloads, trailing escaped spaces and `!` before a highlight (#2988, #2995, #3009, #3018, #3048, #3094, #3095, #3180).
- List items own their paragraphs, fences, comments and nested definitions correctly after empty leads, separating blanks, dedents and quoted lazy markers (#3036, #3059, #3076, #3079, #3087, #3154, #3165, #3173, #3176, #3185, #3190, #3198, #3205, #3239, #3248, #3340).
- Quoted items, colon divs and line blocks release continuation at the right line after closed containers, comments, code spans and dedented fences (#3116, #3124, #3127, #3130, #3132, #3138, #3139, #3141, #3143, #3144, #3149, #3179).
- Fences, comments, attributes and content-column text land in the definition term or description that owns them (#3187, #3193, #3199, #3214, #3226, #3236, #3276, #3287, #3289).
- Footnote definitions keep their body: a nested definition stays at its parent's column, and a marker-line note keeps the lines at its body column (#3026, #3206, #3254, #3262, #3281, #3292, #3295, #3299).
- Rendering, formatting and Markdown export no longer fail or corrupt text when input uses the private-use marker characters (#3106, #3107, #3108, #3146, #3153).
- A static math block keeps its display delimiters, images stay inline in inline hosts, and a no-break space in an attribute value stays itself (#3003, #3007, #3077).
- Table cell hard breaks and discarded short-caption fields are reported as render losses (#3032, #3035).
- Unclosed CODE and RAW fences include their final EOF line in source spans. An unclosed `<code>` in a heading gains no section separator, and a very deep tree reaches the depth error instead of crashing (#3072, #3152, #3160).
- Adjacent alphabetic and Roman ordered lists stay separate, a lone letter follows the shared tie-break, and a raw block converted to code by a profile keeps its source position (#2993).
- `getClassList()` splits each authored class entry on HTML whitespace again, so `{.a class="b c"}` lists `a`, `b` and `c` and `hasClass('b')` matches as in 0.1.9. The merged `class` attribute does not move (#2939, #2940).
- Cloning Ruby and block extension nodes keeps the original children attached to their original parent (#2935).
- Include directives: an option needs no whitespace before its `@`, so `{{ path@shift:1 }}` resolves; a tab before `#section` separates the slot; and naming two sections warns under `include-selection-conflict` and stays literal instead of silently using the second (#2934, #2937, markup-carve/carve#2773).

### Improvements
- An authored id on a footnote reference replaces the generated `fnref` id, and the note's backlink targets it. HTML import pairs a backlink with its reference by target (#3357).
- New render and migration loss codes: `carrier-attribute-dropped`, `carrier-marker-dropped`, `carrier-markers-damaged`, `list-delimiter-changed`, `list-style-dropped` and `djot-footnote-definition-attributes-dropped`. `--allow-loss` accepts them and `definition-list-flattened` (#3013, #3033, #3083, #3274, #3301, #3311, #3316).
- A render loss carries the code `editorial-comment-flattened` on targets that flatten an editorial comment, and `--allow-loss` accepts it. The vendored spec schema's `code` enum does not list it yet (#2964, markup-carve/carve#2791).
- Lint reports a `^` or `<` span marker that the T5 walk leaves unresolved under `table-span-marker-blocked`. A marker under a shorter row reports that no cell is above it (#3422, #3426).
- `--smart-typography quotes-source` and `SmartTypographyMode::QuotesSource` keep source quotes while dashes, ellipses and symbols still resolve (#3067).
- Nested braced emphasis parses, formats and imports from HTML, Markdown and Djot (#3070).
- Task lists render `class="task-list"` and checked items `data-task-state="x"`, and HTML import reads them back with all four extended states (#3071).
- AST contract 1.1 publishes a table's authored `separatorWidths`, and formatting keeps the separator row. Readers still accept 1.0 (#3093).
- Table continuation rows stay in the tree as `cell_wrap` nodes with `table_row.continuationLines`, and verbatim spans carry `cellWraps` (#3335, #3337).
- `cell_wrap` nodes and `cellWraps` entries carry `col` and a source position, and a blocked cell's text from a later `+` line starts with a `cell_wrap` naming that line (#3359, #3371, #3413).
- Roundtrip Markdown export carries element-less containers, composite figure captions, containers inside lists and quotes, definition list depth, fence titles and labels, list styles and reference links (#3033, #3044, #3074, #3209, #3262, #3301, #3311, #3327).
- Roundtrip HTML export carries code block labels and attribute lines, definition lists, captions, cross-references, caption numbers and tab titles (#3162, #3181, #3262).
- Markdown migration reports construct fidelity with source `line:N` paths, and reports dropped destinations, language tokens, trailing raw-span whitespace and decoded whitespace (#2972, #2996, #3004, #3041, #3054, #3057, #3078).
- Markdown table import explains an unescaped code-span pipe, a mismatched header width and an omitted body cell with a warning naming its source line (#2943, #2945).
- `Node::getPreviousSibling()` returns the preceding child of the parent. Custom parent nodes keep their `getChildren()` behavior (#2935).
- `getClassEntries()` returns the authored class entries unsplit and `hasClassEntry()` compares whole entries, beside the split names `getClassList()` reports (#2939, #2940).

### Performance
- Code-fence interruption lookahead uses a closer index instead of rescanning for closers, which removes a quadratic cost on documents with many fences (#3356).
- The Carve writer keeps its escape search local in containers holding images, so large mixed documents no longer slow down sharply (#3380).
- Djot import scans structural prefixes, comment context and delimiters in linear passes, tracks indentation on a stack, and advances quote prefixes by offset instead of copying the line (#2962, #2994, #3112).
- Djot import handles deeply nested image labels, escaped brackets included, without rescanning each label (#3399, #3404).
- Djot delimiter conversion merges accepted ranges once per rule and writes its edits in one pass (#2959).
- Short literal span contents skip recursive inline parsing (#3122).
- Markdown import and export skip unneeded emphasis checks, delimiter caches and loose-list reparsing (#3167, #3183, #3188).
- Markdown table import indexes backtick runs once instead of rescanning after each unmatched opener (#2945).
- HTML import, AST encoding and validation join adjacent text nodes once, and inline padding trims scan only the suffix (#2931).
- Large HTML imports pace garbage collection to avoid repeated scans of live trees (#2932).
- Swatch classes, ordered attributes, callout markers, nested link rewrites and HTML import names are looked up with bounded scans, cursors and membership maps (#2935).
- Footnote lookup caches target counts, backlink lists and marker classes, and batches backlink checks, separator removal and empty-wrapper pruning (#2944).
- Fence indexes use less memory with packed range maxima and replacement metadata limited to the mutable tail (#2930).

## [0.1.11] - 2026-10-06

### Compatibility and migration

With the new engine, lint existing documents before deploying their output.
`fmt --migrate` repairs unambiguous case-only reference misses. Review changes
to collapsed link text and image alt text; include selectors, glossary
references and external fragment links need manual review. See the
[migration guide](https://github.com/markup-carve/carve-php/blob/main/docs/cli.md#exact-case-reference-migration).

### Breaking

- A glossary reference matches its term exactly, under the same comparison as every other name lookup, and a glossary id keeps its case, so two terms differing only in case take two ids (#2895, markup-carve/carve#2739).
- Every destination the sink denylist blanks owes a render-loss row under a new `code` value, `destination-denied`, so the `CARVE-P2-024` enum names three codes rather than two. The row carries the target, `nodeType: inline` and the spec's own message, which says whether a link destination or an image source was blanked. The emitted `href=""` and `src=""` do not move (#2802, #2806, #2804, markup-carve/carve#2681, markup-carve/carve#2686).
- Heading cross-references, numbered caption and equation references, and collapsed
  references that fall back to heading text now compare case exactly.
  Link-definition labels, footnote labels and include fragment selectors already
  did in the previous published engine.
  Case-only mismatches no longer resolve (#2874, #2879, #2888, markup-carve/carve#2732).

- Includes rename colliding explicit ids on any element and give each later
  occurrence its own least free suffix. References written in the same inclusion follow
  the rename (#2876, #2879, #2888, markup-carve/carve#2729,
  markup-carve/carve#2732).

### Fixes


- The duplicate-merge scaling guard passes the structural indexes required by
  the current matcher, so the release check measures its work instead of
  failing on an outdated private-method call (#2923).

- The upgrade guide distinguishes newly exact lookups from labels that already
  matched case exactly, and explains migration limits. Tests keep case-distinct
  numbered captions and equations separate (#2923).

- AST merges and identity snapshots share exact structural indexes instead of repeatedly serializing subtrees. Patch creation walks each pair once, and replay updates a private tree in place. Provenance ancestry and envelope extension checks avoid repeated scans (#2921).

- Default classes are merged in one pass, preserving authored duplicates and the order of newly added classes (#2916).

- A flush-left line below a closed nested fence folds into the outer item rather than opening a block of its own (#2901, markup-carve/carve#2878).
- A paragraph left open below a closed nested fence takes a following flush-left line (#2905, markup-carve/carve#2903).
- A description body folds a flush-left line below it for every lead kind, not only the kinds the earlier fix named (#2906, markup-carve/carve#2904).
- A collapsed reference image no longer resolves against a heading. The implicit heading fallback stays for collapsed reference links, and the correction reaches the renderer and `fmt --migrate` alike (#2902, markup-carve/carve#2900).
- `lint` compares a reference against the rendered heading ids rather than the authored text, and `fmt --migrate` rewrites a case-only reference against those same ids (#2897, #2898, markup-carve/carve#2892, markup-carve/carve#2893).
- `lint` reports a reference image with no matching definition under `unresolved-reference-link`, the rule that already covered reference links, under no new rule id (#2908, markup-carve/carve#2907).
- A backslash inside a quoted attribute value or a quoted title is written only where the reader needs one, so `t\zu` comes back as `t\zu` rather than `t\\zu`, and one rule now serves every renderer, extension and importer (#2774).
- Canonical Carve output preserves parentheses and backslashes under every URL scheme, and leading non-whitespace C0 controls in link and image destinations. Presentation targets keep their destination filtering and loss reports (#2808, #2809, markup-carve/carve#2685).
- An empty footnote or definition body written `{empty}` no longer reports an unattached attribute, a fence's indentation check ignores container padding, and a caret stays literal when its braced closer lies past the bracket run (#2791, markup-carve/carve#2663).
- Blanked-destination loss rows are ordered by document position, so a report bounded to one row keeps the link's rather than one from inside its label (#2803).
- A list table's unconsumed label renders before the HTML table, captioned or not; nested code-group and tabs interiors stay at column zero while their wrapper tags follow the surrounding indentation; and an imported superscript or subscript bracket survives a round trip (#2778, #2771, #2772, #2773).
- `list-item-block-overindented` is reported once at each block's opener instead of once per line, and a continuing table or quote shares one finding with the block it continues (#2779).
- The Markdown importer keeps an autolink whose destination holds unbalanced brackets, reads escaped and multiline reference labels and titles, and leaves a malformed definition as paragraph text (#2770, #2775, markup-carve/carve#2593).
- The Markdown importer preserves nested quote depth across a lazy line with fewer markers, and a padded or tabbed quote marker a list item holds stays inside that item (#2784).
- The Markdown importer keeps a lazy line in an open quoted paragraph below a setext-shaped line, keeps every blank payload line of a fence opened on a marker line, and reads a thematic break on an item line as that item's own block (#2780).
- The Markdown importer preserves the columns after an empty list marker, so immediate code, fences, headings and nested lists stay in the item while outdented text starts its own paragraph (#2786).
- Emphasis inside a link label survives when the surrounding text uses the same kind, on Markdown and on HTML import alike (#2781, #2785).
- The Djot importer pairs emphasis by Djot delimiter ownership and converts orphan attributes, empty definition fences, image alt text and reference links in their source context, while code, destinations and fenced metadata stay opaque (#2792).
- The Djot importer keeps a code fence opaque when prose precedes an indented fence, reads numeric, single-letter and Roman list markers, and tracks each enclosing quote separately so a quote inside an item keeps that item's ownership (#2794).
- PCRE errors in source eligibility checks reject the borrowed HTML path (#2842).
- Preserve multiple table bodies, intermediate body headers, empty bodies, and per-body row-header counts with positional source attributes. Keep authored conflicts and report partition loss. Preserve decimal column widths through AST parsing, source export, and HTML rendering.
- List marker attribute validation keeps subclass results on each parser instance. Subclasses can clear `instanceMarkerAttributeCache` after changing validation settings. Attribute payloads above 2,048 bytes are parsed without retaining them in the cache (#2827).
- A container whose opener metadata is invalid is recovered rather than abandoned, and the gate over recovered containers is capped (#2817, #2819).
- A verse body keeps its ownership boundaries (#2813).
- An escaped citation marker stays literal, and a soft-wrapped citation prefix is read as one (#2826).
- A non-heading AST id survives an ingest that does not preserve attribute order (#2833).
- A table keeps its body metadata, its empty bodies and its decimal column-width precision through AST parsing, HTML import, source export and rendering (#2839, #2840, #2843, #2848).
- A flush-left fence line stays inside a description body's nested fence, and a closed nested lead fence releases the line again (#2875, #2883).
- An attributed table group keeps its attributes through the quote renderer's reduced copying (#2847).
- A failed parse leaves PHP's cycle collector enabled again, and a direct parser call is paced like one made through the converter (#2886).

### Improvements

- Avoid repeated fence and comment scans in nested fences and description bodies (#2927).
- Custom renderers can declare their report target and read converter configuration through renderer capability interfaces, without inheriting a built-in renderer (#2788).
- Built-in renderer target names are available as `RenderTarget` constants. The values `html`, `markdown`, `plain`, `ansi` and `carve` are unchanged, and a custom renderer may still return its own (#2789).
- Malformed inline input is indexed once instead of rescanned per failed bracket opener, heading indexing skips paragraph inline parsing, and clean nested HTML is padded in bulk (#2776).
- Parsing repeats less work: built-in block continuation skips a callback hop, source mapping is skipped where nothing reads it, a fence probe runs only for the delimiter family the line starts with, and list-marker results are reused (#2795, #2796, #2797, #2799).
- MathML-to-TeX selection is shared between the two HTML import paths (#2807).
- Extract HTML import element, attribute, and content-loss checks while preserving diagnostic order and traversal (#2860).
- Extract HTML image, link, and math handlers and node-specific ProseMirror attribute handlers while preserving traversal, attribute precedence, and decoding order (#2859).
- Extract the comment-fence closer scan from body rebasing while preserving closer matching at any column and unclosed-span handling (#2858).
- Extract list, quote, and table extent scans from body rebasing while preserving blank and column checks (#2857).
- Extract code-fence, colon-group, and definition-body extent scans from list-body rebasing while preserving column checks and scan order (#2854).
- Extract the authored-base eligibility probe from list-body rebasing while preserving its early exits and scan order (#2853).
- A block can be selected by id on include, and a colliding explicit id is renamed (#2876, markup-carve/carve#2729).
- `lint` reports a fragment link that matches no id, reading the ids from the caller's own render rather than a default one (#2866, #2880).
- Imported AST contracts are tightened and a parser session is reset between documents (#2812).

### Performance

- AST merges and identity snapshots share exact structural indexes instead of
  repeatedly serializing subtrees. Patch creation walks each pair once, and
  replay updates a private tree in place. Provenance ancestry and envelope
  extension checks avoid repeated scans (#2921).
- Default classes are merged in one indexed pass, preserving authored
  duplicates and the order of newly added classes (#2916).
- Speed up editor batches, attribute-token mapping, table linting and repeated empty-include warnings, and preserve table-warning line numbers after Unicode text and byte ranges after CRLF and CR endings. Editor attribute lines are recognized after bare CR endings (#2912).
- Avoid repeated scans of malformed link destinations, including nested labels and emphasis, and speed up AST merges, Carve rendering of wide trees and platform linting of long destinations (#2911).
- Index table spans, placement and AST alignment (#2899).
- Nested singleton lists accumulate HTML indentation instead of repeatedly copying each child subtree. Task wrappers, callbacks, renderer subclasses, static extensions retain their existing rendering paths. Preformatted bodies preserve their output through the shared layout writer (#2850).
- Borrowed HTML writes plain inline text directly and skips repeated paragraph checks. Native scanning handles longer runs between markers; single-byte gaps avoid scanner setup (#2842).
- Buffered HTML appends handle the first fragment directly instead of packing it into a variadic array (#2837).
- Repeated slash openers around bracket runs reuse failed suffix scans while keeping skipped interiors available. HTML import reports reuse each table's block-cell classification during inspection (#2812).
- Memory is bounded where a document can grow it without limit: footnotes, attribute slots, abbreviations, Markdown escapes, list attribute cache keys and the braced and substitution scan caches (#2864, #2827, #2884).
- Repeated scans are bounded or indexed instead of repeated: failed inline scans, table spans and section boundaries, list spans and colon position maps, citation item positions, definition-list import inspection, imported table rows and sibling positions (#2861, #2848, #2856, #2821, #2815, #2825, #2828).
- Reflection and metadata lookups are cached by class and wire type for AST encoding and decoding and for HTML import (#2814, #2820, #2832, #2830).
- The HTML writer allocates less and routes more work through the borrowed path: bulk scanning of ordinary inline text, large plain paragraphs, marker probes and streaming (#2834, #2838, #2844, #2845).
- Nested container layouts are written without reindenting the subtree, block attributes and table continuations accumulate linearly, and nested parsing and render-hook fallthrough cost less (#2849, #2887, #2851).
- Parser state is copied once where it was copied per detachment, and AST payload walks skip unchanged arrays (#2846, #2829).
- A colon that cannot open an inline extension is rejected before PCRE runs, and PHP's cycle collector is paced during parse and render (#2870, #2871).

## [0.1.10] - 2026-09-29

### Breaking

- `code_block.content` is literal payload text: it keeps the break after its last line, so `""`, `"\n"`, `"a"` and `"a\n"` are four different payloads and HTML adds no newline of its own (#2755).
- Class slots keep the entries the author wrote, empty ones included. `getClassList()`, AST `classes` and ProseMirror `attrs.class` expose that list; `getAttribute('class')` still returns a joined string, and `setClassList()` sets separate entries (#2585, #2582, #2603).
- HTML import uses PHP's native HTML5 parser on PHP 8.4 and later and the libxml one below it, so malformed HTML and diagnostics can differ by PHP version. No new Composer dependency (#2546, #2577).
- `StoredPayloadUpgrade` is gone: a payload stored before the current AST contract has to be upgraded with carve-php 0.1.9 or earlier first (#2259).
- `BlockParser` loses its three protected definition collectors, and `ReferenceDefinitionExtractor` loses `extract()` and `getLayoutEvents()` (#2248, #2249).
- AST ingest refuses a container-internal type inside `children`, a `footnote_ref` with no target and an `admonition` with an empty `kind`, and accepts a `citation` with no `pos` (#2271, #2480, markup-carve/carve#2197).
- The AST schema validator honors `not`, so a payload that keyword rejects is refused where it used to pass (#2409).
- Every empty block container keeps one blank HTML body line, the shape admonitions and block quotes already had (#2256).
- An empty emphasis-family mark throws `SourceUnspellableException`, and a mark whose content is edged with whitespace is written braced (#2207).
- A parenthesized link or image title is prose; only the two quoted spellings are titles (#2195).
- A generated-content `:::` kind parses as a directive rather than an admonition (#2329).
- A task checkbox is read only where the tasklist extension reaches, so `[-]`, `[_]`, `[>]` and `[?]` import as bracket text (#2376, #2415).
- A `"` inside a quoted fence or directive title is dropped and reported; the slot has no escape (#2398).
- The raw-keep report is read off the output rather than a tag roster, which changes which rows an HTML import reports (#2361).
- The ProseMirror wire contract follows the pinned carve-grammars schema, and carries directive, block extension, ruby and small-caps nodes. Older attribute-based inline payloads still read (#2407, #2402).
- The render-loss `code` enum closes at `raw-format-dropped` and `ruby-flattened`. A table section's dropped attributes are reported as `field-unspellable`, `--report-conversion-diagnostics` is no longer gated on `--carve`, and `--allow-loss` accepts two names where it accepted three (#2479).
- Escaped spaces and preserved line-block columns travel as `non_breaking_space` nodes and U+E000 is literal content, so a tree stored under the old marker has to be reparsed from its source (#2468).
- A lone bracket inside a span, link text or inline note is escaped unconditionally, as is a `(` after a paired bare `]`; `f(x)`, `(see above)` and `[a] (b)` stay bare (#2487, #2756, markup-carve/carve#2358, markup-carve/carve#2359).
- A link's or span's edge whitespace stands outside it on HTML import, as one space (#2485, #2534, markup-carve/carve#2365).

### Fixes

- A fence keeps its interior blank lines out of its host's business: it no longer loosens a list item, raises a definition list, absorbs an unmarked line below a quoted item, or drops trailing blanks in a nested item (#2598, #2602, #2610, #2614, #2615, #2702, markup-carve/carve#2550).
- An empty fenced payload renders and writes back as no characters, an all-blank one keeps one line per blank, and the reader tells the two apart (#2725, #2730, #2734).
- A fence closer counts at its opener's column: a closer in the band between the container column and the fence base is payload, a depth-one closer is bounded at the blank, and a below-base run in a nested item folds or hands its closer down (#2609, #2660, #2666, #2690).
- A description body's fence opens on a closer below a lazy line, ends at two blank lines, and a line below the body's column folds into its open paragraph (#2217, #2236, #2686).
- A raw block takes the line its payload shape asks for and sits at its own column in a note body (#2717, #2705).
- A comment span's payload, ownership and closer are read from its opener's column, in every host and across a dedented closer (#2671, #2675, #2655, #2701, #2753).
- A fenced comment keeps payload indentation beyond the host column, and formatting preserves those columns (#2732, markup-carve/carve#2535).
- Blank and whitespace-only lines survive a block comment body, and an open block comment keeps its body past a blank in a loose item (#2511, #2514, #2528, #2508, #2519).
- A line comment ends at an explicit closer and at the combined bold-italic token's closer, and drops one leading space or tab and any trailing space or tab from its content (#2208, #2229, #2442, markup-carve/carve-rs#1951).
- A container label publishes its own inline run, closes on a balanced bracket, and its trailing comment is cut where that run ends rather than at the first marker a closed construct scopes, in the `%%` and the `{%% %%}` spelling alike (#2744, #2712, #2756, #2759).
- List tightness and band ownership are read at every column an item reaches, and a band follower joins the item only while a paragraph is still open (#2715, #2733, #2663).
- A retained list marker below the content column stays text, and a blank after a retained marker paragraph is a boundary (#2750, #2751).
- A continuation marker keeps its own residual column, stays in a nested list, and survives a comment or a code span (#2465, #2467, #2752, #2472).
- A blank inside a sibling sub-list no longer loosens the outer item, and the looseness scan's indentation gate is bounded (#2264, #2267).
- A thematic break leaves no invisible line behind it (#2737).
- A footnote break stays out of a line block's ranges, and a tilde fence behind a task checkbox stays text (#2335, #2367).
- A quote decides a continuation line by its column, ends its paragraph at a comment past its content column, and ends its lazy claim when a fenced block or container fence closes (#2351, #2353, #2652, #2659, #2698).
- An interrupting marker keeps interrupting a quoted paragraph, a setext heading folds where a quote or item holds it, and a below-base colon run stays inside its authored container (#2358, #2321, #2344, #2363, #2618).
- A closed pipe row stays text under an open paragraph and with none above it, a GFM delimiter row needs a pipe, and a row of break-only cells is dropped before rendering (#2364, #2386, #2393, #2354, #2435).
- A spanning cell publishes its resolved extent, a rowspan crossing a row group renders in one body group, and a list in a table cell flattens to its content without a marker reaching the cell as text (#2309, #2292, #2434).
- A colon fence folds into a nested definition term, and an indented one does too; a blank fence line no longer raises the list (#2513, #2543, #2517).
- A tab is counted in codepoints, and a partly consumed container tab's verse line stands on its own line (#2501, #2584, #2588).
- A whitespace-only verbatim line keeps its residue past the host column, in a footnote body and at its fence opener's column (#2581, #2594).
- An endnote backlink folds only into a real paragraph end, and past a block that reaches no output (#2696, #2720).
- A `::: footnotes` marker inside a container renders where it stands instead of moving the endnotes section, and generated `::: toc` content stays at column zero (#2395, #2418).
- A caption slot settles through the finished document, numbers only a bare `#`, and an unresolved reference's given-back lines carry their positions (#2237, #2229, #2252).
- A directive's title is published and rendered where the region it places can hold it, and an explicitly empty title travels as `title: []` (#2352, #2463).
- An empty AST `directive` publishes `children: []` from Carve source and from HTML import (#2464).
- A bracket run is resolved before an emphasis marker scans past it, and both literals a declining run leaves behind are placed (#2723, #2722).
- Combined span delimiters stay literal, a braced span's closer scan steps over an escaped backtick, and a substitution's closer comes from the scan that finds its arrow (#2198, #2223, #2215).
- A flushed run of text flanks a quote as its own last character, and child attributes survive inside an emphasis span (#2200, #2665).
- A bold-italic strong is written nested where its content cannot hug `/*`, and the writer measures the text beside a mention or inline extension opener at the true end of the written run (#2204, #2439).
- The writer writes a fence opener's quoted title once, a figure and its target in one attribute line, adjacent text nodes as one run, and merges an attribute-less definition list into the one before it (#2422, #2423, #2495, #2523, #2493, #2567).
- The writer trims redundant formatting padding around links, moves nested formatting whitespace outside links and spans, and escapes a literal image or link spelling that read back live (#2548, #2527, #2640).
- The writer claims the class slot when an authored class value is empty, writes a soft break in a table cell as one space, and places soft breaks around folded definition-term comments (#2590, #2593, #2606).
- The Markdown target keeps every block a list item holds, a list's tightness, a fenced payload's blank lines, frontmatter, and writes a hard break in a table cell as `<br>` (#2446, #2406, #2416, #2738, #2649, #2484, markup-carve/carve#2363).
- Markdown output reads correctly in a GFM reader, guards a bare email address, keeps an unpaired emphasis run literal, and escapes the bracket that hides a closer (#2500, #2571, #2742).
- The Markdown importer follows the shared converter corpus, so fences, list markers, nested quotes, renumbering, continuation lines, item tables, tab columns, escaping and ordered-marker interrupts match what `carve fmt` writes and cmark-gfm reads (#2266, #2269, #2273, #2275, #2515, #2541).
- The Markdown importer writes every definition, quote and verbatim block where `fmt` writes it, uses a comment for an emptied definition item, and normalizes incidental paragraph indentation (#2280, #2310, #2311, #2314, #2420, #2428).
- The Markdown importer reads indented code in a block quote as a fence, keeps quoted code inside list items, keeps a quoted lazy line in the item whose paragraph it continues, and keeps HTML indentation within containers (#2282, #2283, #2284, #2296, #2684).
- The Markdown importer keeps a code block whose language hint is unsupported, validates complete language hints, and decodes the ones it accepts (#2677, #2706, markup-carve/carve#2522).
- The Markdown importer encodes link and image destinations as URLs, keeps parentheses and autolink destinations, reads an angle-wrapped destination and an invalid one as what they are, and validates link titles (#2676, #2678, #2662, #2653, #2700, #2694).
- The Markdown importer keeps character references, escaped backticks, terminal backslashes, escaped email candidates and multiline emphasis, and normalizes code-span line endings (#2670, #2672, #2683, #2692, #2695, #2668).
- The Markdown importer recognizes CommonMark inline HTML tag boundaries, retains an empty heading as a raw HTML block, resolves references by canonical label, and imports an image description as plain text (#2688, #2693, #2689, #2687).
- The Djot importer folds heading continuation lines, preserves escaped emphasis delimiters, keeps attributes attached to words, and keeps a malformed hashtag attribute as text (#2673, #2674, #2704, #2691).
- The HTML importer keeps a heading, list, code block, table or block quote nested under unsupported elements instead of flattening it to a paragraph; importing a README used to lose every one (#2474).
- The HTML importer keeps every line of a block in the raw block, keeps a raw region that reaches a table cell or caption, and unwraps one a table row cannot hold (#2297, #2370, #2387).
- The HTML importer keeps an unmapped inline's words, carries a code block, ruby or details into an inline-only slot, and keeps an inline element holding blocks inline (#2325, #2383, #2560).
- The HTML importer preserves authored `role` attributes, attributes on empty paragraphs and thematic breaks, an id-bearing div's fence, unspellable classes on generic divs, and a percent sign in an unquoted value (#2521, #2531, #2526, #2535, #2532, #2533, #2502).
- The HTML importer drops an empty class token, a list with no item and an empty heading, and reports each rather than leaving an orphan attribute line (#2488, #2486, #2591, markup-carve/carve#2367).
- The HTML importer normalizes carriage returns, drops the line feed after a `<pre>` start tag, and preserves fragment content, foreign namespaces and colon names (#2505, #2524, #2579, #2580).
- The HTML importer maps table-cell alignment consistently across modes, matches CSS alignment evidence to the element it came from, keeps `valign` in safe mode when the declaration beside it does not map, and inserts the row group HTML5 implies (#2549, #2620, #2637, #2630).
- The HTML importer admits a digit-leading class as a fence kind, derives section ids by the renderer's dedup, and preserves quotes in a details summary's link title (#2551, #2547, #2569).
- The HTML importer honors round-trip markers only in round-trip mode, gives each build its own session, and separates attribute construction from import decisions (#2553, #2552, #2608).
- HTML import parity reaches comments beside dropped elements, empty links, math attributes, definition lists, caption separators, a bare `pre`, a nested table and a processing instruction (#2536, #2544, #2574).
- HTML import reports a missing `ext-dom` capability explicitly, and Composer lists the extension as optional (#2550).
- A raw HTML import is attributed by the identity of the element emitted, so twins, a raw `<head>` container and its descendants are reported against the element kept, and trusted stored source draws no guessed loss row (#2426, #2429, #2430).
- A raw-kept element reports its refused attributes, a MathML element kept as raw is reported preserved, and a refused declaration inside a preserved `style` is reported as a refusal (#2338, #2391, #2421, #2613, #2599).
- A style-unmapped row names the CSS declaration it is about, and the `element-unwrapped` row reads as what becomes of an unsupported element in block context (#2576, #2475).
- An import that reaches its diagnostic cap returns the converted document with a `diagnostics-truncated` row instead of refusing (#2424).
- A space-encoded destination is not reported as a dropped href, `LinkPolicy` reads the host a browser reads, and a denied-scheme destination imports as its content (#2327, #2328, #2334).
- A `<math>` carrying no TeX imports as its text where its tokens are linear, and a formula beside its hidden-MathML fallback image imports once (#2485, markup-carve/carve#2365).
- Blocks flattened into a pipe-table cell are reported at their input paths, a multi-line HTML comment in a cell is dropped, and one among cell blocks is spelled inline (#2425, #2499, #2510).
- A figure/target id collision is reported with the shared message, and the shared attribute line is named when a figure's id is dropped (#2503, markup-carve/carve#2386).
- An empty ordered task checkbox is reported when whitespace follows its marker, described the same way at both entry points, and no loss row is claimed where marker padding turns the content into indented code (#2411, #2437).
- The BBCode importer spells the four formatting tags the way the Carve writer would, escapes what a post's own text forms beside a converted tag, drops a stray close tag, and keeps a character reference as its text (#2213, #2225).
- The autolink extension decodes backslash escapes in a bare URL (#2258).
- A definition's destination is read as `link_destination`, so one `fmt` pass no longer loses the definition, and a title may hold a closing parenthesis in both quote forms (#2192, #2193).
- An empty term marker with trailing whitespace reads exactly as the bare marker, and a comment or definition past a term's column folds into the term (#2219, #2586).
- A node pulled in by a sliced include keeps its own file's coordinates, CRLF and multibyte sources included (#2187).
- A profile is no longer asked about the internal `Caption` node (#2316).
- HTML rendering writes an ingested citation group's escaped `raw` when the citations extension is off, on every target and through CLI JSON input (#2291, #2293).
- The ProseMirror bridge round-trips definition nodes and carries abbreviation and citation definitions with their authored positions (#2346).
- A hyphen-only line block keeps its text unpadded when formatted (#2639).
- ANSI output preserves every code payload line, including trailing blanks (#2743, markup-carve/carve-js#2357).
- Unquoted attribute values match the grammar: they reject pipes and backslashes and accept an opening brace, and the writer quotes a backslash so its output parses back (#2572, #2578).
- Class hardening removes refused entries independently, so `{class="javascript:alert(1)" .b}` keeps `b`, and a structural container dedupes its classes from the same pool the renderer uses (#2585, #2617).
- AST child mutations keep parent links consistent, move a child out of its previous parent, and reject cycles and duplicate bulk children before changing the tree (#2550).
- Six fuzz shapes now answer the way the oracle does (#2648).
- Nested code-span formatting is fixed, as are three lint diagnostics, a comment-span tightness and a table's wire partition (#2612, #2646).
- The canonical writer no longer spells `{loose}` on a one-item list whose own blank line already says it: the looseness re-parse read the writer's own sentinels as source (#2763).
- `carve lint` reports an indented raw `=FORMAT` fence as `fence-delimiter-indentation`; `fence-opener-fallback` stays reserved for an invalid info string (#2767).

### Improvements

- HTML indentation uses native tag searches instead of scanning every padding byte in PHP, reducing nested list and quote rendering time. Multiline attributes and preformatted payloads keep their existing bytes.

- Editor-facing AST APIs for node identity, annotation ranges and provenance sidecars, plus reversible AST patches carrying revision fingerprints (#2456).
- Editor sessions with bounded HTML streaming, and plain paragraphs reused across updates (#2624, #2626).
- `MarkupCarve\Carve\Ast\AstEnvelope` reads and writes the versioned AST interchange envelope, so a payload from a newer contract, one needing a missing extension, and a foreign vocabulary are each refused distinctly (#2453).
- The Carve writer exposes a bounded conversion-diagnostics report for what it cannot spell, with the CLI flag `--report-conversion-diagnostics` (#2331).
- Ruby annotations survive AST JSON interchange as ordered base and annotation pairs, with `base(annotation)` reported as `ruby-flattened` and accepted by `--allow-loss` (#2290).
- Line-block ranges, explicit sections and block table cells decode, render and write (#2319).
- A citation item's own mode is read rather than only the group's, and AST ingest names its standalone `citation` limitation in the error message (#2322, #2287).
- A block extension is read and the fallback it declares is rendered, and an opaque JSON object inside its payload stays an object through both bridges (#2323, #2408).
- Figure nodes expose `getTargets()`, `getCaption()` and `getCaptions()`, and every renderer, the numbering pass and the linter read a figure through that one decomposition (#2260).
- Table heads and feet keep their attributes through AST exchange and HTML import; the source and text targets report an attribute they cannot spell (#2473).
- `carve lint` gains reference, footnote and container diagnostics, a nested `::: references` report under `--extension citations`, complete default triggers, and an attribute scope that matches the writer's (#2417, #2600, #2607, #2682).
- List tables import per the contract, `--list-table` is available, and a list table writes as a pipe table on the Markdown target (#2525).
- HTML import recognizes explicit code-language hints on code blocks and on Sphinx, GitHub and MediaWiki wrappers (#2504, markup-carve/carve#2387).
- The HTML importer carries its tree and decisions in one typed result, with shared shapes typed and structural scans separated (#2557, #2621, #2623).
- Document line normalization and byte mapping are extracted, and HTML import loads its DOM through one loader that restores the caller's libxml error mode (#2556, #2332).
- The BBCode passes copy text up to the next bracket instead of trying two anchored patterns per byte, and skip the repair parse where the converted output carries no unescaped ASCII punctuation (#2220, #2240).
- Resolving a position reads the document's index rather than rescanning its line's prefix, which the single-line documents the BBCode repair parse produces made quadratic (#2247).
- A document is reparsed only for a heading the failed label could name (#2246).
- An HTML migration performs roughly a third fewer re-parses: a list item's attribute payload is validated once, and the escape search parses each candidate once (#2477, #2478, #2487, #2494, #2542).
- Fence-ownership tracking that nothing read is gone, and a spanning cell's extent is settled without it (#2619).
- Migration reports verify literal text (#2625).
- The spec corpus pin reaches carve `aa3678a2` (#2254, #2409, #2749, #2757).
- Nested note blocks stay inside collected list chunks (#2628).
- A cross-reference label asks the budget before rendering (#2658).
- Importing deeply nested HTML scans less indentation per level (#2766).

## [0.1.9] - 2026-09-19

### Added

- `ProseMirrorToCarve::degradedAttributes()`, a second report channel for what a conversion carried in a lesser form (#2175).

### Changed

- **A mention loss that keeps the text is reported as degraded, not dropped** (#2175). A display label that differs from the `id`, a label that is not text, and a name the mention grammar rejects move from `droppedAttributes()` to `degradedAttributes()`, keyed and worded as carve-rs and carve-grammars write them. An attribute on the text path stays dropped, and its reason names the node kind, so a tag is no longer described as a mention.

### Fixed

- **The ProseMirror bridge drops a mention or tag that carries no name and reports it** (#2176), so a node with neither an `id` nor a `label` is left out and named in `droppedAttributes()` under its node kind, no field having held a name. It used to reach the writer, which refused the whole document. `CarveRenderer` still throws for a tree an API caller builds that way.
- **A caption's `#` placeholder is literal inside inline markup** (#2181, markup-carve/carve#2112). `^ a *# x* b` keeps its `#`, a later top-level `#` still numbers, and the Carve writer stops escaping the bare one, which is what the other engines write.

[0.1.11]: https://github.com/markup-carve/carve-php/compare/0.1.10...0.1.11
[0.1.10]: https://github.com/markup-carve/carve-php/compare/0.1.9...0.1.10
[0.1.9]: https://github.com/markup-carve/carve-php/compare/0.1.8...0.1.9
