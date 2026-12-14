[Docs](../README.md) › [Configuration](../configuration.md) › Data anonymization

# Data anonymization

A production database pulled into a development environment routinely carries personal data: names, addresses, mail addresses, password hashes. Under the GDPR that data has no place in a non-production system without a reason. The `anonymize` block masks it as part of the sync, so the plaintext never sits in the copy waiting for someone to remember a cleanup step.

## Configuration

Rules live on the **target** client, keyed by table and column:

```yaml
target:
  db:
    name: app
  anonymize:
    fe_users:
      email: email
      password: hash
      name:
        strategy: static
        value: 'Redacted'
    sys_log:
      details: 'null'
```

A column takes either the strategy name directly, or an object when the strategy needs a parameter.

::: warning Quote `null`
`details: null` is a YAML null and reads as "no strategy configured", which the tool rejects. Write `details: 'null'` with quotes.
:::

## Strategies

| Strategy | Parameter | What lands in the column |
|----------|-----------|--------------------------|
| `null` | — | `NULL` |
| `static` | `value` (required) | the configured value, the same for every row |
| `hash` | — | the MD5 of the previous value |
| `email` | — | the MD5 of the previous address plus `@example.invalid` |
| `fake:name` | — | one of a pool of ~20 plausible full names |
| `fake:phone` | — | `+1-202-555-01XX`, a reserved, never-routable number |

The `email` strategy hashes the existing address rather than numbering rows, which means it needs no primary-key column and works the same whether the table calls it `id`, `uid` or nothing at all. The result stays unique per distinct address, so uniqueness constraints and joins on the address survive, and `example.invalid` is reserved by RFC 2606 and can never receive mail.

`hash` is the right choice for anything that must stay distinguishable without being readable, password hashes above all: the copy keeps a value in the column, but it is no longer the hash that protects the production account.

`fake:name` and `fake:phone` exist for QA/demo data that should look real rather than obviously masked. Both pick deterministically from the existing value's hash, the same way `email` does: no primary key needed, and the same source value always produces the same fake one, so re-running a sync doesn't reshuffle names between screenshots. `fake:name` draws from a small, fixed pool (`AnonymizationStrategy::FAKE_NAMES`), so a large table will visibly repeat names — it trades variety for staying inside a single SQL statement, with no new dependency and no per-row database round trip. `fake:phone` always lands in `555-0100`–`555-0199`, the line-number range the North American Numbering Plan reserves for fiction — unlike the rest of the `555` exchange, guaranteed never assigned to a real subscriber.

## Pseudonymization and the salt

`hash` and `email` store an unsalted MD5 of the previous value. The same value always gives the same result, which keeps joins and screenshots stable, but for low-entropy values such as e-mail addresses a word list recovers the original. Treat the masked copy as pseudonymized data, not as anonymous.

An `anonymize_salt` on the target is concatenated before hashing:

```yaml
target:
  anonymize_salt: a-long-random-string
  anonymize:
    fe_users:
      email: email
```

The same salt gives the same output, so a run stays comparable with the last one, while a word list alone no longer works. Keep the salt out of the masked copy and treat it like a secret. It is sent to the database as a hex literal and masked in the log and in error messages, but it is not hidden from the process list of the machine that runs the masking statement, where it is easy to decode.

## Presets

Every TYPO3 project ends up masking the same handful of `fe_users`/`be_users` columns. `preset: typo3` expands to that canned rule set, using nothing but the strategies above:

```yaml
target:
  anonymize:
    preset: typo3
```

is equivalent to writing out:

```yaml
target:
  anonymize:
    fe_users:
      email: email
      name: {strategy: static, value: 'Redacted'}
      first_name: {strategy: static, value: 'Redacted'}
      last_name: {strategy: static, value: 'Redacted'}
      middle_name: {strategy: static, value: ''}
      address: {strategy: static, value: ''}
      telephone: {strategy: static, value: ''}
      fax: {strategy: static, value: ''}
      zip: {strategy: static, value: ''}
      city: {strategy: static, value: ''}
      country: {strategy: static, value: ''}
      company: {strategy: static, value: ''}
      www: {strategy: static, value: ''}
      title: {strategy: static, value: ''}
      description: {strategy: static, value: ''}
      mfa: 'null'
    be_users:
      email: email
      realName: {strategy: static, value: 'Redacted'}
      description: {strategy: static, value: ''}
      password_reset_token: {strategy: static, value: ''}
      mfa: 'null'
```

TYPO3 declares its text columns `NOT NULL DEFAULT ''`, so they are blanked with an empty string: a `null` strategy there aborts the sync under strict SQL mode. Only the `mfa` columns, which hold the TOTP secrets, are nullable.

The preset leaves `username` and `password` alone, so a synced dev copy stays usable, and it leaves `fe_users.felogin_forgotHash` alone because EXT:felogin is optional and a rule on a missing column aborts the sync. Add it by hand when the extension is installed:

```yaml
target:
  anonymize:
    preset: typo3
    fe_users:
      felogin_forgotHash: {strategy: static, value: ''}
```

The columns exist in TYPO3 12.4, 13.4 and 14 (checked on the `main` branch). Tables that hold personal data of their own, `sys_log` and the session tables among them, are not covered by a column rule: leave them out of the sync with `ignore_table` or empty them with `truncate_tables`.

A table alongside `preset` merges into it column by column: a column the preset already covers is overridden, a new one is added, and every other preset column stays as the preset defined it.

```yaml
target:
  anonymize:
    preset: typo3
    fe_users:
      telephone: hash   # overrides the preset's blank value for this one column
    tt_address:
      email: email      # a table the preset doesn't know about, kept as-is
```

The preset assumes TYPO3 core's own `fe_users`/`be_users` schema. A table or column that doesn't exist (a heavily customized installation, or a framework other than TYPO3) fails the same way a hand-written rule against the wrong column would: the anonymize statement aborts the sync rather than silently masking nothing, since every rule still runs in the single database invocation and transaction described below.

## When it runs

Masking is its own phase, between the import and `post_sql`:

```text
dump → transfer → import → after_dump → anonymize → post_sql
```

That order is deliberate. It runs after every import step, so rows brought in by [after-dump import](options.md#after-dump-import) are masked too, and before `post_sql`, so your own statements already see masked data.

Every rule is applied in one database invocation and one transaction. A failing statement aborts the sync and rolls back the rules before it, so the copy is never half masked. That holds when every masked table is InnoDB, which TYPO3 uses. A MyISAM table cannot be rolled back, so discard the copy after a failure either way. Reporting success while leaving a copy full of plaintext behind would defeat the point of the feature.

An abort does not undo the import, so a failed masking step leaves the target with unmasked data. The error says so, and the plaintext dump is removed from both endpoints (an endpoint with `keep_dumps` keeps it). Do not use that copy: sync again or clear the database.

A failed `after_dump` import is handled the same way: the main dump is already in the target, so the error says so and the plaintext dump is removed. A failed main import may or may not have written rows, so its error says the target "may hold unmasked data", and the dump stays so the import can be retried.

Masking is independent of how the target's credentials were obtained. It applies just the same when they come from [framework auto-detection](../background.md) via `path` as when the `db` block is written out in full.

## Skipping anonymization

When a run needs the real data, `--no-anonymize` ignores the target's `anonymize` rules for that run, `preset` included:

```bash
bin/sync-tool -f config.yaml --no-anonymize
```

The sync prints a notice that masking was skipped. Nothing changes in the configuration file, so the next run without the flag masks again. The target then holds production data, so treat it as such. The `anonymize` command refuses the flag.

## Only on the target

`anonymize`, `anonymize_salt`, `pii_check` and `pii_ignore` on the `origin` are rejected during validation. Masking rewrites rows in place, and on the origin that would rewrite the system being copied from.

## Unmasked personal columns

A rule only protects the columns it names, so a table nobody wrote a rule for goes into the copy as it is. Before the dump, the sync therefore compares the origin's text columns with your rules and reports those whose name looks personal:

```text
WARNING: 2 columns look personal and have no anonymize rule (checked by name on the origin, no data was read):
  tt_address.email  suggestion: email
  tt_address.mobile  suggestion: fake:phone
Add a rule, list the column under pii_ignore, or set pii_check: off.
```

The check reads the schema only, never a row. It looks at the text columns of the base tables (views are left out; on PostgreSQL only the `public` schema), and at the tables the dump contains: `ignore_table` and a narrowed `tables` list are respected. Names are compared case-insensitively.

It runs as part of a sync that creates a dump, and only when the target has `anonymize` rules. An import of an existing dump, a dump-only run, `--dry-run`, the [`anonymize` command](#anonymizing-an-existing-database) and `--no-anonymize` do not run it. With `--output=quiet` a `warn` report is not shown, `strict` still stops the sync.

```yaml
target:
  anonymize:
    preset: typo3
  pii_check: strict            # off | warn (default) | strict
  pii_ignore:
    - sys_template.*           # every column of a table
    - '*.mail_template_id'     # a column name in any table
```

| Mode | What happens |
|------|--------------|
| `warn` | The report appears as a warning and the sync goes on. |
| `strict` | The sync stops before anything is dumped, so nothing leaves the origin. A check that cannot run also stops it. |
| `off` | No check. |

The match is by name, in whole parts: `sender_mail`, `senderMail`, `vorname` and `phone` match, `mailer_id` does not. It knows e-mail, phone, first and last names, address, street, ZIP code, city, birth date, IBAN and IP columns. A listing the tool cannot read is never taken for a clean schema: `warn` reports that the origin could not be checked, `strict` stops. It does not know free text, JSON or serialized values, uploaded files, or any column whose name gives nothing away, and `username` and `password` stay out on purpose, because the `typo3` preset leaves them alone. A quiet check is therefore no proof that the copy is clean.

## What masking cannot do

The strategies cover replacing values in existing rows. Everything else stays the job of [`post_sql`](options.md#post-import-sql):

```yaml
target:
  anonymize:
    fe_users:
      email: email
  post_sql:
    # Drop rows that have no place in a development database at all
    - "TRUNCATE TABLE sys_refindex;"
    - "DELETE FROM sys_log WHERE tstamp < UNIX_TIMESTAMP() - 2592000;"
```

For tables that should never be copied in the first place, `ignore_table` or a [partial sync](options.md#partial-sync) is cheaper than copying and then masking.

## Masking runs with the import

The statements run on the target, right after the dump has been imported. A run that imports nothing therefore masks nothing: `keep_dump` and `--keep-dump` leave the *unmasked* dump of the origin lying in the target's dump directory, and so does `--dry-run`. Treat such a dump as production data, or let the sync finish and mask.

## Anonymizing an existing database

A local copy that already holds production data, for example one synced before `anonymize` was configured, can be masked in place:

```bash
bin/sync-tool anonymize -f config.yaml
```

The command applies the target's `anonymize` rules, `preset` included, to the target database as it is. There is no dump, transfer or import, and only the target is contacted, so a config whose origin is production works unchanged.

Because the change cannot be undone, the command:

- works on a local target only and refuses a remote one
- refuses a target marked `protect: true`
- fails when the target has no `anonymize` rules
- asks before it starts (`This irreversibly anonymizes the local database "db". Continue?`), skipped with `--yes`, `--dry-run`, `--mute`, `--output=quiet` or `-n`. Without a terminal it stops and asks for `--yes`
- dumps the target first with `--backup-before-import` or `backup_before_import: true`, and applies `keep_dumps` to those backups
- refuses options that only make sense for a sync, such as `--tables`, `--where` or `--reverse`, instead of silently ignoring them

Neither `post_sql` nor the `scripts` lifecycle hooks run around it.

## PostgreSQL

The same rules work unchanged. The tool emits the dialect of the configured database system, so `hash` becomes `md5(col)` and `email` becomes `md5(col) || '@example.invalid'`. See [PostgreSQL](postgresql.md).

Table and column names are double-quoted, so PostgreSQL matches them by their exact case: write `realName`, not `realname`, for a column created as `"realName"` (the way TYPO3 creates it), and the reverse for a column created unquoted, which PostgreSQL stores in lowercase. A name written in the wrong case fails the statement and aborts the sync. A schema-qualified table such as `public.fe_users` works on PostgreSQL only, MySQL reads it as one table name.
