# First-party PHP regression tests

- Load packaged code in disposable test databases. Never bootstrap the screenshot
  site or send real mail/HTTP requests.
- Add a reproducing regression for each fix and applicable normal, boundary,
  malformed-input, failure/retry, permission, and timezone cases.
- Restore hooks, static registries, user context, and external fixtures.
  Avoid TRUNCATE in transactional tests: it commits fixture data.
  Put WordPress doubles in isolated subprocess fixtures.
- Add PHPDoc to new classes, methods, and functions. Assert observable behavior.
- Review complete stdout/stderr: warnings, notices, incorrect usage, database errors,
  and unexpected logs. Identify intentional diagnostics by their exact tests.
- Run relevant WordPress/PHP and single-site/multisite checks through the escalated
  Laragon runner documented in the source checkout.
- Maintain CORE-COVERAGE.md. Report gaps honestly, without exhaustive-coverage
  claims or unmeasured percentages.

