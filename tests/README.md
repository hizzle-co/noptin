# PHP regression tests

The PHPUnit configuration at the repository root discovers `test-*.php` files
recursively. Run `phpunit` from the plugin root, or use the persistent Laragon
runner from the sibling `noptin-premium` checkout:

```sh
php scripts/phpunit-local.php
php scripts/phpunit-local.php --filter Test_Unsubscribe_Links
php scripts/phpunit-local.php --multisite
```

The Laragon runner's default covers the cached WordPress 6.4 and latest environments.
Setup, version selection, and prerequisites are documented in the sibling
`noptin-premium/tests/README.md`.

First-party regressions belong here so CI runs them on both supported WordPress
versions and in single-site and multisite modes. Database checks use WordPress test
fixtures and the shared `Noptin_Regression_Test_Case`, which restores hooks and email
context and blocks external HTTP and mail delivery. Tests must restore any additional
static registries they mutate. Never bootstrap the developer's local site here.

Tests load this plugin's packaged Composer dependencies. When a regression needs
new dependency behavior, update composer.json, composer.lock, and the tracked vendor
files together; changes in a sibling library checkout do not reach this suite.

Test method names must differ from their class names, ignoring case. PHP 7.4
treats matching names as old-style constructors, which can execute test bodies
before PHPUnit setup and leak hooks or options into other tests. Keep test
methods named for the behavior they verify.

Six regression fixtures under `fixtures/isolated` define WordPress doubles and run
in clean PHP subprocesses through `Test_Noptin_Isolated_Regressions`. They load only
this repository's packaged `build` code, do not load WordPress, and do not require
sibling source checkouts or installed add-ons. An assertion failure or PHP diagnostic
in a child process fails the parent PHPUnit test.

Third-party plugin checks, connection-library checks, and browser fixture helpers
remain in `noptin-premium/tests`; its README lists the retained scripts and reasons.

## CI installer checks

Run `node --test tests/install-wp-tests.cjs` to check archive downloads, HTTP 504
retries, redirects, release refs, partial-install repair, and permanent HTTP errors
against a local fixture server. It requires Node, Bash, curl, tar, and PHP and never
creates a database. Set `NOPTIN_TEST_BASH` when Bash is outside PATH.

The CI installer downloads the test library and config sample from one GitHub
archive instead of WordPress SVN. The latest option pins the core archive to the
resolved release and uses its matching release branch for tests; exact patch
versions keep their release tags. Completed files are moved into place only after
HTTP success.

See [CORE-COVERAGE.md](CORE-COVERAGE.md) for the inventory and remaining gaps; [AGENTS.md](AGENTS.md) defines regression conventions.
