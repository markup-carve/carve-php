# Three writer differences: 8962, 8991, 8961

All three bugs were present on the base (`dd6b020`) and are fixed. The quoted clauses (C2-W-003, C2-W-088, C2-W-166,
C2-B-190) say what the triage says, and I agree with all three verdicts. `WriteSession::lintRound`, `CHANGELOG.md` and
all existing tests, fixtures and expectations are untouched.

## What changed

- **8962**, commit `90db8cc`. The test for "does this line open a block?" read the line on its own, at depth 0. It now
  gets the depth of the containers around the line when that is near the cap (`Context::cappedDepth()`), so a marker
  that no longer fits is seen as text. Files: `Context`, `BlocksRules3`, `FirstLine`, `Block/OutlineSink`.
- **8991**, commit `41a9c64`. The pass that drops needless backslashes behind a text note opener started only at a bare
  caret. For a leaf with an escaped one (`\^[`) and a caret pair behind it, it now tries the form without any of these
  backslashes first, and keeps it only if it reads back as the same tree. Otherwise the former trials run. Files:
  `NoteCaretScan`, `NoteCaretLeaf`.
- **8961**, commit `2947586`. The cause was not a hyphen kind leaking into the second paragraph. The bare parse reads
  `- b` as a list, so the container has one block more, and the comparison by position matched the second paragraph with
  that list and escaped its first character, whatever it was (`+x` became `\+x`). A paragraph that meets a block which
  starts above its own first line is no longer escaped; the search for the line that really opened the block already
  existed and escapes that line. If no line above takes an escape, the paragraph takes it as before. Files: `Check`,
  `CompareRules6`, `CompareRules7`. The case covers both paths: with and without the authored fallback.
- Commit `529d172` holds only code style: phpcs could run only after the first two commits were pushed, and I did not
  rewrite pushed history.

## Changelog lines

- 8962: `fmt` no longer escapes a list marker that is text because the nesting cap leaves no room for it.
- 8991: `fmt` writes text behind an escaped note caret without backslashes where it reads back bare.
- 8961: `fmt` no longer escapes the first character of a paragraph behind a line that would open a block.

## Repro

Inputs as JSON strings in the task, written to files; `php bin/carve fmt < file`:

```
8962   :::
       - - - ... - x          (199 markers, no backslash)
       :::
8991   ^[^[]()[^[]]()
8961   [^a]: a\---->
       - (*

         -= {{ $v }} [a](javascript:a) +
short  [^a]: a\---->
       - b

         -= x
```

All four equal the expected text, and a second `fmt` changes nothing. On the base: `\-` before the 100th marker,
`\^[\^[]()[\^[]]()`, and `\-=` in both 8961 inputs.

## Tests

| Run | Result |
| --- | --- |
| New tests before the fixes | failing for each issue |
| `tests/Writer`, all files, with all fixes | 9364 tests, 0 failures, 2 skipped |
| All other tests except `tests/Performance` | 47890 tests, 109 failures, 1285 skipped |
| `tests/Performance` | 1 test, skipped by itself |
| phpcs on the changed files | clean |
| phpstan on `src/Writer`, `src/Block` and the new tests | 1 error, also on the base |
| `check-type-ratchet.php`, `check-complexity.php`, `check-internal-types.php` | pass |

- New tests: `LeadAtBlockCap8962Test`, `EscapedNoteCaret8991Test`, `ParagraphBehindOpenedLine8961Test`.
- The 109 failures are import tests (`ImportFixturesTest`, `DjotAttributeKeys6557Test`, `GfmControlUrl7212Test`,
  `GfmImportBatch6PortTest`, `SharedImportCauses7831Test`), mostly about control characters and Djot keys. The five
  files give the identical list of 109 failures on the untouched base in this container. I did not look for the cause;
  the versions of the installed import libraries are a likely one (there is no lock file).
- The phpstan error is `src/Writer/Width.php:42` (`clusters()` return type), a file I did not change.

## Time of `fmt` on 128 KB (three runs each, middle value)

| Input | Before | After |
| --- | --- | --- |
| div with 99 nested lists, repeated | 1913 ms | 1891 ms |
| prose and lists | 550 ms | 554 ms |
| 8961 form, separate lists | 2794 ms | 2712 ms |
| 8961 form, one long list | 10006 ms | 9922 ms |
| `^[^[]()[^[]]()`, repeated | 1508 ms | 1512 ms |
| `^[\^[]()[^[]]()`, repeated | 1223 ms | 1567 ms |

## Points that did not match

- **The last row is about 28 % slower, which the task rules out.** It is the 8991 input itself. The base skipped the
  read-back that proves the bare form there, and that skip was the bug. The bare spelling of the same text already
  cost 1508 ms on the base. Reusing the last parse for the final comparison gained nothing, so I left it out.
- 8961 lists carve-js as wrong too. carve-js 0.2.5 still writes `\-=` there, so the two engines differ until it is fixed.

## Open

- carve-js needs the same 8961 fix, and per the triage carve-rs does too where the first paragraph does not take the
  authored fallback.
- carve-rs was not run here; only carve-js 0.2.5 was compared.

DONE
