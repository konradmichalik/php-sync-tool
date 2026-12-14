[Docs](../README.md) › [Configuration](../configuration.md) › Options

# Options

Configuration for lifecycle scripts, post-import SQL, logging, cleanup, jump hosts, and more.

## Lifecycle Scripts

Run custom commands at different stages of the sync, per endpoint:

```yaml
origin:
  script:
    before: /var/www/scripts/pre-export.sh
    after: /var/www/scripts/post-export.sh
    error: /var/www/scripts/export-error.sh

target:
  script:
    before: php artisan down
    after: php artisan up && php artisan cache:clear
    error: php artisan up
```

- `before`: runs before the export/import work starts
- `after`: runs after it completes
- `error`: runs if the sync fails, and when `Ctrl+C` or `SIGTERM` interrupts it after the `before` scripts have finished (needs the PHP `pcntl` extension)

Every block runs on the machine driving the sync, in the order root, `origin`, `target`, and not on the endpoint it is written under. `scripts` is accepted as an alias for `script`.

## Post-Import SQL

Run SQL statements on the target after the import, useful for anonymizing data or resetting environment-specific values:

```yaml
target:
  post_sql:
    - "UPDATE sys_domain SET hidden = 1;"
    - "UPDATE be_users SET email = CONCAT('test-', uid, '@example.com');"
```

## Data Anonymization (GDPR/DSGVO)

Masking personal data is configuration, not a hand-written recipe. Declare the rules per table and column and the tool applies them after the import:

```yaml
target:
  anonymize:
    fe_users:
      email: email
      password: hash
```

See [Data Anonymization](anonymization.md) for the available strategies, the phase order and the PostgreSQL dialect. `post_sql` remains the place for everything masking cannot express, such as deleting rows outright.

::: tip
Combine either with [Partial Sync](#partial-sync) (`--tables` / `--where`) to leave bulky or sensitive tables behind entirely, rather than copying and then masking them.
:::

## After-Dump Import

Import an additional SQL file after the main import completes:

```yaml
target:
  after_dump: /path/to/additional.sql
```

Or from the CLI:

```bash
bin/sync-tool -f config.yaml --target-after-dump /path/to/additional.sql
```

## Logging

Write a log file, optionally as structured JSON lines for aggregation systems:

```yaml
log_file: /var/log/php-sync-tool.log
json_log: true
```

Equivalent CLI flags:

```bash
bin/sync-tool -f config.yaml -l /var/log/sync.log --json-log
```

Secrets (passwords, credentials) are sanitized from every logged message.

## Dump Directory

Change where temporary dump files are written (default: `/tmp/`):

```yaml
origin:
  dump_dir: /var/backups/db/
target:
  dump_dir: /home/user/dumps/
```

::: warning
Use a unique directory per project to avoid conflicts with dump retention.
:::

## Dump Retention

Keep only the N most recent dumps in `dump_dir`:

```yaml
origin:
  dump_dir: /var/backups/db/
  keep_dumps: 5   # keep the last 5, delete older ones
```

::: danger
Retention deletes older dump files in `dump_dir`. Point it at a dedicated directory used only for this project's dumps.
:::

## Linking Hosts

For projects with several config files, define hosts once and reference them with the `@name` syntax. Hosts live in `~/.sync-tool/hosts.yaml` (or an extra file passed with `-o`):

```yaml
# hosts.yaml
prod:
  host: prod.example.com
  user: deploy
  path: /var/www/html/typo3conf/LocalConfiguration.php

staging:
  host: staging.example.com
  user: deploy
  path: /var/www/html/typo3conf/LocalConfiguration.php
```

```yaml
# config.yaml
origin:
  link: "@prod"
target:
  link: "@staging"
```

```bash
bin/sync-tool -f config.yaml -o hosts.yaml
```

## Import Confirmation

Any run that writes to the target, its database or its files, asks for confirmation before it starts:

```text
This overwrites the remote (prod.example.com) database. Continue? (yes/no) [no]:
```

The question names what the run writes. With `--with-files` it reads `This overwrites the remote (prod.example.com) database and files. Continue?`, with `--files-only` (or `--with-files` plus `keep_dump`) it reads `This overwrites files on the remote (prod.example.com) system. Continue?`. A run whose endpoints share host and database only dumps the database, but it still asks when it syncs files onto the target. Two different `path` values on one host count as different data, so such a run imports.

A run without a terminal (CI pipelines, Deployer, cron, `docker compose exec -T`) cannot answer the prompt, so it stops with an error instead of reporting a success that changed nothing. `-n` / `--no-interaction`, quiet output (`--quiet`, `--mute`, `--output quiet`) and `--dry-run` never ask. Skip the prompt explicitly with `--yes` / `-y`:

```bash
bin/sync-tool -f config.yaml --yes
```

## Protect Host

Prevent accidental writes to a critical system entirely. When an endpoint marked `protect: true` is used as the **target** of a run that imports a dump or syncs files, the sync is refused with an error before any change is made, regardless of `--yes`:

```yaml
origin:
  host: prod.example.com
  user: deploy
  path: /var/www/html/LocalConfiguration.php
  protect: true
```

Mark every production host `protect: true` so it can only ever be a sync **source**, never overwritten.

## Backup Before Import

An import replaces what the target holds. `backup_before_import` dumps the target first, while it is still intact, so there is something to go back to:

```yaml
backup_before_import: true
```

Or for a single run:

```bash
bin/sync-tool -f config.yaml --backup-before-import
```

The file lands in the target's `dump_dir` as `sync-tool_backup_<database>_<timestamp>_<random>.sql.gz` and holds the whole database, even when the sync itself is a partial one. It is written before `clear_database`, before `truncate_table` and before the import.

::: warning
The backup counts as one of this tool's dumps, so `keep_dumps` retention can delete it like any other. Give a target you rely on this for either no `keep_dumps` or enough room for both files.
:::

## Dump Check

Before the import, the tool checks the dump it is about to load in three steps. A dump that was cut short by a full disk, a killed process or a broken transfer is not empty, and importing it into a target that `clear_database` has just emptied loses data.

1. **It exists and has content.** The cheapest way to catch a dump that was never written.
1. **The archive is intact.** For a gzipped dump, gzip's own checksum is verified. It is the only thing that separates a stream which decompressed correctly from one that merely decompressed: a damaged archive still yields its last lines. This reads the dump a second time, which is real work on a large one.
1. **The dump tool finished.** One of the last lines must open with the line that tool writes at the end (`-- Dump completed on` for MySQL and MariaDB, `-- PostgreSQL database dump complete` for PostgreSQL). The line has to open with it, not merely contain it somewhere, so a row that happens to carry the same text cannot vouch for a dump that stops mid-statement.

A file passed with `--import-file` only goes through the first two steps. It was not written by the tool, so it may be hand-written or dumped without comments and never carry that line.

The check is on by default and can be turned off for a run:

```bash
bin/sync-tool -f config.yaml --no-check-dump
```

```yaml
check_dump: false
```

::: warning
`--skip-comments` in `additional_dump_options` suppresses that trailer, so a dump written with it never passes the check. Turn `check_dump` off in that case.
:::

## Long-Running Syncs

A sync has no overall time limit. Dumps, transfers and imports of a large database run as long as they keep making progress. What ends a run is a connection or transfer that has stopped:

- rsync gives up after 600 seconds without any data moving.
- The SSH connections rsync and a jump host open drop a dead peer after about two minutes without an answer.
- The connection for remote commands sends a keepalive every 60 seconds, so an idle firewall does not cut it while a long dump runs.

## Reverse Origin and Target

Swap origin and target for a single run:

```bash
bin/sync-tool -f config.yaml --reverse
```

## Jump Host

Reach servers that are only accessible through a bastion. Tunnelling uses the system SSH client (`ssh -J` / ProxyJump):

```yaml
origin:
  host: internal.server.local
  user: app_user
  path: /var/www/html/config.php
  jump_host:
    host: bastion.example.com   # public bastion
    user: bastion_user          # optional (defaults to endpoint user)
    port: 22                    # optional (defaults to endpoint port)
    ssh_key: /home/user/.ssh/bastion_key  # optional
```

A sync reuses one connection per endpoint (`ControlMaster`, kept for 60 seconds after the last command) instead of repeating the handshakes through the bastion. If no private socket directory is available, each command opens its own connection.

## Console Commands

Override the paths to required binaries per endpoint. The key is the binary it replaces, so it depends on the endpoint's `db.type`:

```yaml
origin:
  console:
    php: /usr/local/bin/php
    mysql: /usr/local/mysql/bin/mysql
    mysqldump: /usr/local/mysql/bin/mysqldump
```

Which names apply follows the database system, because MariaDB 11 deprecated the `mysql` and `mysqldump` symlinks:

| `db.type` | client | dump |
|-----------|--------|------|
| `mysql` | `mysql` | `mysqldump` |
| `mariadb` | `mariadb` | `mariadb-dump` |
| `postgres` | `psql` | `pg_dump` |

The endpoint is asked which of the two MySQL-family sets it actually has, so a MariaDB 11 host is addressed by its own names even when nothing set `db.type`. A configured name that is present always wins, so MariaDB 10, which ships both sets, keeps whatever was asked for. Naming a binary under `console` skips the question entirely.

The tool also asks the server for its version, reports it under `-v`, and leaves `--no-tablespaces` off the dump for a MySQL older than 5.6, which does not know the option. A server that will not answer is not an error; the dump then uses the options every supported release understands.

## SSH Port

```yaml
origin:
  host: prod.example.com
  user: deploy
  port: 2222   # default: 22
```

## Naming Hosts

Descriptive names improve log readability:

```yaml
origin:
  name: Production
  host: prod.example.com
target:
  name: Local Dev
  path: /var/www/local/config.php
```

## Clear Database

Drop all target tables before importing for a clean slate:

```bash
bin/sync-tool -f config.yaml --clear-database
```

## Partial Sync

Sync specific tables, optionally with a `WHERE` clause:

```bash
# Only selected tables
bin/sync-tool -f config.yaml --tables=users,orders

# A subset of rows
bin/sync-tool -f config.yaml --tables=orders --where="created_at > '2024-01-01'"
```
