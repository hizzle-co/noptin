# Core PHP regression coverage

This is a behavior inventory, not measured line coverage or a promise that every
edge case is tested. Tests load packaged code in disposable WordPress databases.
Browser interactions and all third-party combinations require separate checks.

| Feature | Regression files | Boundaries covered |
| --- | --- | --- |
| Conditions and merge values | Core/test-conditional-operators.php, test-conditional-url-comparison.php, test-literal-merge-tag-values.php, test-merge-tag-regex.php | Positive/negative complements, lists, empty/zero, malformed operands, numeric/date ranges, unrelated URLs, slashes/query/fragment, literal input, paired brackets and braces, encoded attributes, nested tags, allowlisted outer names, authored fallbacks with literal delivery data, mismatched delimiters |
| Subscriber lifecycle | Subscribers/test-subscriber-lifecycle-logging.php, test-subscriber-change-hooks.php, test-subscriber-upsert-tags.php, test-subscriber-deletion.php | Status transitions, nested saves, failed writes/retries, exact association, metadata/log/task cleanup, deletion results |
| Fields and preferences | Subscribers/test-fields-rest-api.php, test-segment-field-save.php, test-text-field-sanitization.php, test-preferences-policy.php, test-manage-preferences-hooks.php | Permissions, schemas, ownership, all subscription states, forged properties, address collisions, double opt-in, malformed requests |
| Privacy | Subscribers/test-privacy-callbacks.php | Registrations, Unicode/options/false/zero export, exact email lookup, missing records, paged erasure, repeat erasure, neighbor isolation, deletion failures |
| Public forms | Forms/test-form-*.php, test-public-form-optin.php | Validation, permissions, opt-in, existing records, redirects, literal values |
| Campaign records | Emails/test-campaign-revisions.php, test-campaign-permissions.php, test-campaign-non-rest-permissions.php | Revision reads/saves, parent validation, metadata isolation, permissions |
| Composition and previews | Emails/test-plain-text-content.php, test-test-email-identity.php, test-template-inclusion.php, test-email-web-fonts.php, test-email-image-widths.php | Outlook image widths in nested columns, section sizes, padding, margins, explicit dimensions, inherited and root font sizes, mixed em/rem/pt spacing, CSS imports, font faces, conditional media queries, inline styles, zero/empty, Unicode/entities, HTML removal, links/lists/images/preformatted text, converter reuse, preview identity |
| Sending | Emails/test-bulk-email-*.php, test-successful-send-reports.php, test-sending-start-rest.php, test-staging-emails.php | Batching, locks/recovery, sendability, limits, outcomes/retries, accounting |
| Calendar and post emails | Emails/test-recurring-calendar.php, test-new-post-notifications.php, test-post-email-background.php; Automation_Rules/test-date-trigger.php | Leap years, short months/day recovery, fixed-clock monthly scheduling and year rollover, skipped days, invalid/manual schedules, timezones, idempotence, disable cleanup, digests |
| Automations | Automation_Rules/test-*.php; Abilities/test-automation-events.php, test-automation-write-licenses.php | Actions, subjects, conditions, loops/paths, history, deferrals, licensing/discovery |
| Tasks | Tasks/test-*.php | Claims/locks, arguments, relationships, permissions, secondary IDs, historical query dates |
| Activity/dashboard | Subscribers/test-subscriber-activity-*.php; Dashboard/test-*.php | Chronology, subscriber/run/iteration isolation, retries, migration, timezone dates, growth, attention, chart preloads, first-send eligibility and read-only welcome previews, published forms and active workflows |
| Admin APIs and exports | Abilities/test-*.php; Core/test-support-export.php, test-settings-api.php, test-datastore-rest-fields.php; Subscribers/test-export-context.php | Permissions, schemas, selection boundaries, redaction, malformed input |
| Extensions/licensing | Extensions/test-*.php; Core/test-license-maintenance.php | Registration/catalog metadata, API behavior, license maintenance |
| Dependencies/isolated regressions | Core/test-datastore-*.php, test-isolated-regressions.php; fixtures/isolated | Dates, persistence transitions, partial deletion counts and record IDs, independent cleanup, replacement scheduling guards, rollback after last-row and empty deletes, REST contracts, subprocess diagnostics |

## Remaining work

- Recurring dispatch around site midnight; ambiguous/nonexistent DST wall times;
  malformed imported timing settings; recorded-send rescheduling across DST changes.
- Legacy anniversary registration and dispatch.
- Interrupted large imports/exports and additional corrupt historical datasets.
- Privacy child-cleanup failure after deleting the subscriber; explicit retention
  policy for personal data embedded in task arguments.
- Additional network-admin permissions and third-party compatibility.
- Historical upgrade paths beyond the activity migration fixtures.

Add a reproducing regression for each behavior fix and applicable normal,
boundary, failure, permission, and timezone cases. Review complete stdout/stderr.
Identify intentional diagnostics individually; never hide warnings for a green run.


## Validation for the initial expansion

The initial expansion added six regression families with 123 cases and 428 assertions.

| Runtime | WordPress | Site modes | Result |
| --- | --- | --- | --- |
| PHP 7.4.33, full suite | 6.4 | Single site and multisite | 1,012 cases; 37 feature-dependent skips; no failures |
| PHP 7.4.33, full suite | 7.2 | Single site and multisite | 1,012 cases; 21,636 assertions; no failures or skips |
| PHP 8.3.16, added families | 6.4 and 7.2 | Single site and multisite | All 123 cases pass in each configuration |

Complete output was reviewed. The empty-digest deletion message comes from
Test_Post_Email_Background::test_digest_with_no_subscribers_completes_cleanly;
the injected scheduler-failure message comes from
Test_Subscriber_Activity_Migration_Tasks::test_scheduler_failure_and_retry.
No unexpected PHP diagnostics occurred. Each run removed its temporary database.

Follow-up compatibility review added eight recorded-send rescheduling cases, including saved 730-day intervals. These reproduce and guard against an introduced 366-day cap; existing positive intervals remain supported.

Follow-up validation: all 32 recurring-calendar cases pass on PHP 7.4 and 8.3,
WordPress 6.4 and 7.2, single site and multisite. The broader 301-case calendar,
Date-trigger, post-notification, and digest check passes on both WordPress
versions with PHP 7.4 (5,751 assertions each). Complete output was reviewed;
only the verified empty-digest diagnostic appeared. The full-suite results above
precede this follow-up correction; they were not rerun for the one-line cap removal.
