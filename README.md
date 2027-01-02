# carve-php

[![CI](https://img.shields.io/github/actions/workflow/status/markup-carve/carve-php/ci.yml?branch=main&style=flat-square)](https://github.com/markup-carve/carve-php/actions)
[![Coverage](https://codecov.io/gh/markup-carve/carve-php/branch/main/graph/badge.svg)](https://codecov.io/gh/markup-carve/carve-php)
[![Latest Stable Version](https://img.shields.io/packagist/v/markup-carve/carve-php?style=flat-square)](https://packagist.org/packages/markup-carve/carve-php)
[![Total Downloads](https://img.shields.io/packagist/dt/markup-carve/carve-php?style=flat-square)](https://packagist.org/packages/markup-carve/carve-php)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%209-brightgreen.svg?style=flat-square)](https://phpstan.org/)
[![PHP Version](https://img.shields.io/badge/php-%3E%3D8.2-8892BF.svg?style=flat-square)](https://php.net)
[![Software License](https://img.shields.io/badge/license-MIT-green.svg?style=flat-square)](LICENSE)

carve-php parses, renders, lints, formats, and imports Carve for PHP applications. See the [Carve documentation](https://markup-carve.github.io/carve/) for the language.

## Install

```sh
composer require markup-carve/carve-php
```

Requires PHP 8.2 or later with `ext-ctype` and `ext-mbstring`. Import needs `ext-dom`; Markdown and GFM import also need `league/commonmark:^2.10.10`, and Djot import needs `php-collective/djot:0.1.39`.

## Usage

```php
use MarkupCarve\Carve\Carve;

$html = Carve::render("# Title\n\nSome *strong* text.\n");
$source = Carve::importDocument('<p>Hi <em>there</em></p>')->source;
$canonical = Carve::format($source);
```

## Semantic Git diffs and merges

Put Composer's `vendor/bin` on your PATH and check `carve git --help`. Add this line to `.gitattributes`, or to `.git/info/attributes` for a private setup.

```gitattributes
*.crv diff=carve merge=carve
```

Enable both drivers in each clone. Installing the package or adding attributes alone leaves Git's configuration unchanged.

```sh
git config --local diff.carve.command 'carve git diff'
git config --local merge.carve.driver 'carve git merge --markers %O %A %B %P'
```

Try `git diff -- "chapter one.crv"`. Git supplies the path and both revisions. The driver prints ordered tree changes with short previews and treats a missing side as empty. Rewrapped prose and indentation changes that preserve the tree are silent. Hard breaks, link targets, and code whitespace still count. Both equal and changed comparisons return 0. Git still uses bytes for status, exit codes, and storage. Hosting sites keep their own diffs. Use `git diff --no-ext-diff` for a text patch.

Git passes the base, ours, theirs, and display path as `%O %A %B %P`. The driver merges independent edits using core syntax. If our version already has the merged meaning, it keeps our bytes. Otherwise it verifies that the canonical source reparses to the merged tree before replacing `%A`. Driver errors return 2 and leave our file intact.

Conflicts return 1 and report the reason and tree path. With `--markers`, the file contains both complete versions between conflict markers. Omit the flag to keep our file intact. Inspect the three stages with `git show ":1:chapter one.crv"`, `git show ":2:chapter one.crv"`, and `git show ":3:chapter one.crv"`. Resolve the content, remove the markers, then run `git add -- "chapter one.crv"` and `git merge --continue`.

## Documentation

- [Carve documentation](https://markup-carve.github.io/carve/)
- [Carve playground](https://markup-carve.github.io/carve/playground)
- [PHP library guide](https://github.com/markup-carve/carve-php/blob/main/docs/README.md)
- [API reference](https://github.com/markup-carve/carve-php/blob/main/docs/api.md)
- [Library options](https://github.com/markup-carve/carve-php/blob/main/docs/options.md)
- [Command line guide](https://github.com/markup-carve/carve-php/blob/main/docs/cli.md)
- [Standard extensions](https://github.com/markup-carve/carve-php/blob/main/docs/extensions.md)
- [ProseMirror / Tiptap bridge](https://github.com/markup-carve/carve-php/blob/main/docs/prosemirror.md)
- [Migration guide to the typed API](https://github.com/markup-carve/carve-php/blob/main/docs/migration.md), [0.1 to 0.2 migration guide](https://github.com/markup-carve/carve-php/blob/main/docs/migration-0.1.md)
- [Development and verification](https://github.com/markup-carve/carve-php/blob/main/docs/development.md)

### Typed lint rule settings

Pass `new Rules([new RuleSetting(LintRule::PlatformMentionToken, RuleState::Off)])` as `Options` `rules`. Existing string keyed maps such as `['platform-mention-token' => RuleState::Off]` continue to work. For renderer modes, use `Tabs::bundle(TabsMode::Aria)` or `Citations::bundle(CitationMode::AuthorDate)`.
