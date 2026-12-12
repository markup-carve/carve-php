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

Requires PHP 8.2 or later. Import needs `ext-dom`; Markdown and GFM import also need `league/commonmark:^2.10.10`, and Djot import needs `php-collective/djot`.

## Usage

```php
use MarkupCarve\Carve\Carve;

$html = Carve::render("# Title\n\nSome *strong* text.\n");
$source = Carve::importDocument('<p>Hi <em>there</em></p>')->source;
$canonical = Carve::format($source);
```

## Documentation

- [Carve documentation](https://markup-carve.github.io/carve/)
- [Carve playground](https://markup-carve.github.io/carve/playground)
- [PHP library guide](docs/README.md)
- [API reference](docs/api.md)
- [Library options](docs/options.md)
- [Command line guide](docs/cli.md)
- [Standard extensions](docs/extensions.md)
- [ProseMirror / Tiptap bridge](docs/prosemirror.md)
- [Migration guide to the typed API](docs/migration.md), [0.1 to 0.2 migration guide](docs/migration-0.1.md)
- [Development and verification](docs/development.md)

### Typed lint rule settings

Pass `new Rules([new RuleSetting(LintRule::PlatformMentionToken, RuleState::Off)])` as `Options` `rules`. Existing string keyed maps such as `['platform-mention-token' => RuleState::Off]` continue to work. For renderer modes, use `Tabs::bundle(TabsMode::Aria)` or `Citations::bundle(CitationMode::AuthorDate)`.
