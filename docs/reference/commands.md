[Docs](../README.md) › [Reference](../reference.md) › Console commands

# Console commands

Every command of `bin/sync-tool`. Options shared by all syncing commands are in the [CLI options](cli.md).

| Command | Purpose |
|---------|---------|
| `sync` | Synchronize, the default when no command is named |
| `pull <environment>` | That environment's database into this project |
| `push <environment>` | This project's database into that environment |
| `init` | Ask a few questions and write `.sync-tool/` for this project |
| `environments` | List the synchronizations this project is configured for |
| `anonymize` | Mask the local target database in place, without a sync |

## sync

Synchronizes a database, and optionally files, between two systems. It is the default command, so `sync` can be left out.

```bash
bin/sync-tool [OPTIONS] [ORIGIN] [TARGET]
bin/sync-tool -f config.yaml
bin/sync-tool production local
```

| Argument | Description |
|----------|-------------|
| `ORIGIN` | Origin host name from the host file |
| `TARGET` | Target host name from the host file |

Both are optional. When omitted, configuration comes from `-f` or [discovery](../configuration/discovery.md). Called with no arguments on a terminal, the tool offers every sync it can find and runs the one you pick. Without a terminal it reports that configuration is missing.

<details>
<summary>Output of bin/sync-tool --help</summary>

```text
Description:
  Synchronize a database (and optionally files) between systems.

Usage:
  sync [options] [--] [<origin> [<target>]]

Arguments:
  origin                                                 Origin host name from the host file
  target                                                 Target host name from the host file

Options:
  -f, --config-file=CONFIG-FILE                          Path to a configuration file
  -m, --mute                                             Mute console output
  -y, --yes                                              Skip the import confirmation prompt
      --dry-run                                          Resolve and report without export/transfer/import
  -r, --reverse                                          Swap origin and target
  -i, --import-file=IMPORT-FILE                          Import from an existing dump file
      --dump-name=DUMP-NAME                              Custom dump file name
      --keep-dump                                        Keep the dump and skip the import
      --clear-database                                   Drop all tables before import
      --backup-before-import                             Dump the target database before it is overwritten
      --tables=TABLES                                    Comma-separated list of tables to sync
      --where=WHERE                                      WHERE clause for mysqldump
      --additional-dump-options=ADDITIONAL-DUMP-OPTIONS  Extra options for the dump binary
  -t, --type=TYPE                                        Framework: TYPO3|Symfony|Drupal|WordPress|Laravel
      --no-rsync                                         Disable rsync (use SFTP fallback)
      --use-rsync                                        No-op: rsync is enabled by default (db-sync-tool compatibility)
      --no-anonymize                                     Skip the target anonymize rules and import unmasked data
      --no-check-dump                                    Import without checking the dump for content first
      --with-files                                       Enable file synchronization alongside the database
      --files-only                                       Synchronize only files, skip the database
      --files-target=FILES-TARGET                        Target path of the first files entry
  -l, --log-file=LOG-FILE                                Write log output to a file
      --json-log                                         Format log output as JSON lines
      --check-for-updates                                Check Packagist for a newer release
  -o, --host-file=HOST-FILE                              Additional hosts file to merge
      --force-password                                   Force interactive password authentication
      --use-rsync-options=USE-RSYNC-OPTIONS              Additional rsync options
      --output=OUTPUT                                    Output mode: interactive|ci|json|quiet [default: "interactive"]
      --origin-path=ORIGIN-PATH                          Override origin path
      --origin-name=ORIGIN-NAME                          Override origin name
      --origin-host=ORIGIN-HOST                          Override origin host
      --origin-user=ORIGIN-USER                          Override origin user
      --origin-password=ORIGIN-PASSWORD                  Override origin password
      --origin-key=ORIGIN-KEY                            Override origin key
      --origin-port=ORIGIN-PORT                          Override origin port
      --origin-dump-dir=ORIGIN-DUMP-DIR                  Override origin dump dir
      --origin-keep-dumps=ORIGIN-KEEP-DUMPS              Override origin keep dumps
      --origin-db-name=ORIGIN-DB-NAME                    Override origin db name
      --origin-db-host=ORIGIN-DB-HOST                    Override origin db host
      --origin-db-user=ORIGIN-DB-USER                    Override origin db user
      --origin-db-password=ORIGIN-DB-PASSWORD            Override origin db password
      --origin-db-port=ORIGIN-DB-PORT                    Override origin db port
      --target-path=TARGET-PATH                          Override target path
      --target-name=TARGET-NAME                          Override target name
      --target-host=TARGET-HOST                          Override target host
      --target-user=TARGET-USER                          Override target user
      --target-password=TARGET-PASSWORD                  Override target password
      --target-key=TARGET-KEY                            Override target key
      --target-port=TARGET-PORT                          Override target port
      --target-dump-dir=TARGET-DUMP-DIR                  Override target dump dir
      --target-keep-dumps=TARGET-KEEP-DUMPS              Override target keep dumps
      --target-db-name=TARGET-DB-NAME                    Override target db name
      --target-db-host=TARGET-DB-HOST                    Override target db host
      --target-db-user=TARGET-DB-USER                    Override target db user
      --target-db-password=TARGET-DB-PASSWORD            Override target db password
      --target-db-port=TARGET-DB-PORT                    Override target db port
      --target-after-dump=TARGET-AFTER-DUMP              Additional dump to import on the target after the main import
  -h, --help                                             Display help for the given command. When no command is given display help for the sync command
      --silent                                           Do not output any message
  -q, --quiet                                            Only errors are displayed. All other output is suppressed
  -V, --version                                          Display this application version
      --ansi|--no-ansi                                   Force (or disable --no-ansi) ANSI output
  -n, --no-interaction                                   Do not ask any interactive question
  -v|vv|vvv, --verbose                                   Increase the verbosity of messages: 1 for normal output, 2 for more verbose output and 3 for debug
```

</details>

## pull

Pulls the database of a named environment into this project.

```bash
bin/sync-tool pull production
```

An environment is a host from `hosts.yaml` or a file in `.sync-tool/`. The other side comes from the `local` block in `.sync-tool/defaults.yaml`. See [Configuration discovery](../configuration/discovery.md#the-local-block). Every [CLI option](cli.md) applies to `pull` as well, apart from the `ORIGIN` and `TARGET` arguments, which the environment name replaces, and `--config-file` and `--host-file`, which `pull` and `push` ignore.

## push

Pushes this project's database into a named environment, the reverse of `pull`.

```bash
bin/sync-tool push staging
```

## init

Asks a few questions and writes `.sync-tool/` for this project.

```bash
bin/sync-tool init                 # set the project up
bin/sync-tool init -e staging      # add another environment to it
```

| Option | Short | Description |
|--------|-------|-------------|
| `--environment` | `-e` | Name of the environment to set up (default: `production`) |
| `--force` | | Overwrite existing files without asking |

Run in a project that already carries a `defaults.yaml`, `init` keeps it and only adds the environment: the framework and this machine are asked about once, not again for every environment. `--force` rewrites the defaults from fresh answers.

`init` needs a terminal; it refuses to run without one rather than writing files from defaults.

## environments

Lists the synchronizations this project is configured for, one command per line. It needs no terminal, which makes it usable from a script or a Makefile.

```bash
bin/sync-tool environments
```

<details>
<summary>Example output: a project with the environments production and staging</summary>

```text
 * sync-tool pull production
 * sync-tool push production
 * sync-tool pull staging
 * sync-tool push staging
```

</details>

## anonymize

Masks the local target database in place, without a sync, using the target's `anonymize` rules.

```bash
bin/sync-tool anonymize -f config.yaml
```

The options and safeguards are described under [Anonymizing an existing database](../configuration/anonymization.md#anonymizing-an-existing-database).
