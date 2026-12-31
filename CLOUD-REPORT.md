# Cloud report: b1-php-export

Base: `main` at f9cad27c0. Three of the five issues are fixed, two are blocked because their text could not be read.

| Issue | State |
| --- | --- |
| carve-php 7926, refused link under the comment profile | fixed |
| carve-php 7943, denied destination on an extension node | fixed |
| carve 8928, `carve.autolink` and `MAILTO` | fixed from the spec; the issue text was not read |
| carve 8936, tab in an ANSI table cell | **not done**, issue text not readable |
| carve 8934, abbreviations in the Markdown export, and the export docs | **not done**, issue text not readable |

## Blocked: the issues of the repository carve

GitHub access of the session covers carve-php only. `api.github.com` and the pages on `github.com` answer 403 for issues
of markup-carve/carve. Cloning worked, so the spec (b95d5dd line, 0.2.4) and carve-js 0.2.5 were read instead.

- 8936: the tab is there on the base. A tab counts as one column for the width of the box and is written as a tab, so the
  borders shift. carve-js 0.2.5 writes the same bytes. The export text is outside the spec (C2-T-003). Open: spaces up
  to a tab stop (4 or 8, counted from the cell or from the line), one space, or something else; the same for a code span
  in a cell; plain text. Nothing was guessed.
- 8934: the base writes `*[HTML]: Hyper Text` as a line of its own and each use as `<abbr title="Hyper Text">HTML</abbr>`,
  and carve-js 0.2.5 writes the same bytes. What the issue wants instead is unknown and C2-T-003 leaves it open. The
  docs were not changed for the same reason. The export section is in `docs/README.md`; the details are in
  `docs/export.md` of carve-js.

## What changed

### 7926 (`Write a refused comment link as text in Markdown and ANSI`)

Taken from `prep/comment-links-7926` and its later correction on `prep/cloud-batch-1227`, joined into one commit, with one
policy check less per link. The output is that of the issue, byte for byte. One recorded output changed
(`TypedTextExportTest/outputs.json`, comment profile, ANSI): C2-H-163 and the issue decide it.

Compared with carve-js 0.2.5 on 45 sources. The Markdown and ANSI output is equal except:

- `*a*[](javascript:1)*b*`: `**a**<strong>b</strong>`, carve-js `**a****b**`, which reads as one strong.
- `*a.*[b](javascript:1)`: `<strong>a.</strong>b`, carve-js `**a.**b`, which does not close the strong.
- `[a [x *y*](javascript:1) b](https://e.org)`: a refused link inside another link keeps its marks and has no report;
  carve-js writes plain text and reports it. The issue calls this case correct, so it stays.

Not in the issue and left: the plain-text export gives the right text, but does not report `destination-denied` as carve-js does.

### 8928 (`Autolink: read a bare mailto URL in any case`)

`MAILTO:a@b.co` got the destination `mailto:MAILTO:a@b.co`. C2-X-073 makes a bare `mailto` URL a core autolink, and
C2-I-124 makes its body the destination, so it is now `MAILTO:a@b.co`, as `<MAILTO:a@b.co>` gives. The case is kept, as
`HTTPS://x.org` keeps it. carve-js 0.2.5 still has the bug. Please compare with the Expected section.

Left open: `Navigation::autolink(['MAILTO'])`, a scheme option in capitals, still links no email address.

### 7943 (`Report a blanked destination of an extension node where it is written`)

Not the code of `prep/denied-report-7943`; it follows the review comment in the issue. The host marks an attribute it
blanked, and the output writer reports it. An attribute list that is discarded gives no report, one written twice gives
two. A renderer still never sees the denied value. HTML and reports equal carve-js for `details`, `spoiler` (block and
inline), `codeGroup`, `tabs` (also on one tab), `listTable`, `colorSwatch`, `codeCallouts`, `tocPlacement` and `glossary`.

Cases left as they were:

- `{ping="https:a javascript:x"}` and `{ping=javascript:x}` are blanked without a report, on core links and on extension
  nodes, in both engines. C2-H-159 and C2-H-160 read as if they should be reported; C2-H-161 names no report.
- `--url-policy '{"deny":["ftp"]}'` with `href=javascript:x`: no report here, one in carve-js. The value passes the policy
  (C2-H-160) and is blanked by C2-H-161, which says that such a value is no sink that `urlPolicy` governs.
- `{href=""}`: no report here, one in carve-js. An empty destination has no scheme and passes (C2-H-159).
- `{ping=ftp:x}` under a policy that denies `ftp` was reported before, but when the attributes are read, not written.
- A renderer that copies the blanked value into a new `Attribute`, or writes it in a `raw` node, gives no report.

## Tests

New: `RefusedCommentLinkTest` (9 tests), `BlankedDestinationReportTest` (12), one test in `NavigationTest`. With the source of the
base, 17 of these 22 fail. The other 5 pin output that must not change (other profiles, no false report).

| Run | Result |
| --- | --- |
| `phpunit tests/Export` | 655 tests, 71,882 assertions, green |
| `phpunit tests/Extension` | 2,079 tests, 11,665 assertions, green |
| `phpunit tests/PublicApi` | 431 tests, 12,518 assertions, green |
| `--filter ClauseCases` | 2,209 tests, 16,290 assertions, 489 skipped by the suite, green |
| `--filter` for Markdown and ANSI exports and the public surface, final code | 64 tests, 2,467 assertions, green |
| `--filter 'UrlPolicy\|DeniedRange\|Destination\|RenderLoss\|OutputWriter'`, final code | 1,044 tests, 2 failures, both on the base too |
| `--filter 'Structured\|HostCopies\|Navigation\|Autolink\|CommentLink\|TabAttributes\|TypedTextExport'`, final code | 299 tests, 1 failure, on the base too |
| `phpcs`, whole repository | exit 0 |
| `phpstan analyze` | 43 errors, the same 43 as on the base |
| `check-type-ratchet.php`, `check-complexity.php`, `check-internal-types.php` | exit 0 |

The three failures are in `SharedImportCauses7831Test` and `GfmControlUrl7212Test`. These two classes have the same 9
failures on the base; they read control characters in Markdown import, and the installed league/commonmark is 2.13.2.

The three directory runs came before the last small edit of 7926 (a cheaper condition with the same result); the runs marked "final code" and
ClauseCases came after it. Not run: the whole suite, other PHP versions than 8.3.6.

## Time

User CPU in ms, best run, base and branch. The machine was noisy: the same row moved by up to 50 % between runs. The comment
profile refuses more than 100,000 bytes, so its rows use 99 KB; the others use 128 KB.

| Input | Base | Branch |
| --- | --- | --- |
| Markdown export, comment, links | 89.5 | 87.5 |
| Markdown export, comment, links that touch marks | 105.9 | 115.7 |
| Markdown export, comment, refused links | 128.9 | 128.9 |
| ANSI export, comment, links | 35.4 | 36.9 |
| ANSI export, comment, refused links | 70.8 | 74.7 |
| Markdown export, full profile | 80.9 | 81.7 |
| `carve.autolink` render | 280.5 | 269.2 |
| `carve.tabs` render | 2,477 | 2,482 |
| `carve.tabs` render, every node denied | 2,070 | 2,344 |

No difference stands out from the noise. In three later runs of the tabs side by side, the branch took 4 to 13 % more without
a denied value (2,684 to 3,256 against 2,788 to 3,390) and from 2 % less to 40 % more with one, where it now builds the reports.
A quiet machine should confirm the tabs rows and the row of links that touch marks.

## Repro

```sh
printf '[x *y*](javascript:1) z\n' | bin/carve render --to markdown --profile comment -
printf '[a[^n] ^[note]](javascript:1)\n\n[^n]: N\n' | bin/carve render --to markdown --profile comment -
printf '[x *y*](javascript:1) z\n' | bin/carve render --to ansi --profile comment - | cat -v
printf '[a[^n] ^[note]](javascript:1)\n\n[^n]: N\n' | bin/carve render --to ansi --profile comment - | cat -v
printf 'MAILTO:a@b.co and a@b.co\n' | bin/carve render --extensions '["carve.autolink"]' -
printf '{href=javascript:x}\n:::: tabs\n::: tab "One"\nF\n:::\n::::\n' | bin/carve render --extensions '["carve.tabs"]' -
```

Standard output on the branch, then the new line on standard error of the last command:

```text
x y z
a[^n\] note
x y z
a[^n] note
<p><a href="MAILTO:a@b.co">MAILTO:a@b.co</a> and <a href="mailto:a@b.co">a@b.co</a></p>
<div class="tabs" href="" role="group" aria-label="Tabs"><input type="radio" name="tabs-1" id="tabs-1-0" checked><label for="tabs-1-0">One</label><div class="tab-panel" role="group" aria-label="One"><p>F</p></div></div>
<stdin>:1:1: error destination-denied Blanked a denied destination scheme
```

On the base: `[x **y**]() z`, `[a\[^n\] note]()`, both ANSI lines styled with a dim ` ()`, `href="mailto:MAILTO:a@b.co"`,
the same tabs HTML and no line on standard error for the tabs.

## Changelog lines

- Under the `comment` profile, the Markdown and ANSI exports write a link with a refused destination as its text, not as a link with an empty target (#7926).
- `carve.autolink` reads a bare `mailto:` URL in any case. `MAILTO:a@b.co` no longer links to `mailto:MAILTO:a@b.co` (markup-carve/carve#8928).
- A denied destination in the attributes of an extension node is reported with `destination-denied` where it is written (#7943).

## Points of the task that did not match

- The issues of carve are not readable from this session, see above.
- `TypedMarkdownListTable.php` and `TypedMarkdownTables.php` were not touched.
- The branch was pushed early, then rewritten once to keep one commit per issue.
- Still open: 8936 and 8934 with the export docs, and the comparison of 8928 with its Expected section.

BLOCKED - issues 8934 and 8936 of markup-carve/carve could not be read (403), so they are not fixed; 7926, 7943 and 8928 are done
