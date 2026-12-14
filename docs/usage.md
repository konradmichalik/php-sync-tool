# Usage

How to run a sync with php-sync-tool: by environment name, with command line arguments, with a configuration file or with named hosts. Framework pages show how credentials are read from each supported application.

| Page | What's inside |
|------|---------------|
| [TYPO3](usage/typo3.md) | `LocalConfiguration.php`, `settings.php` or `.env`, per TYPO3 version |
| [Symfony](usage/symfony.md) | `DATABASE_URL` in `.env`, or `parameters.yml` for old versions |
| [Drupal](usage/drupal.md) | `settings.php`, with Drush as fallback |
| [WordPress](usage/wordpress.md) | `wp-config.php` |
| [Laravel](usage/laravel.md) | `.env` |

## Set up a project and sync by name

1. Run `init` in the project. It detects the framework from the files in the working directory, proposes the credential file it found and asks for the first environment:

   ```bash
   bin/sync-tool init
   ```

1. Check the two files it wrote:

   ```text
   .sync-tool/
   ├── defaults.yaml   # framework plus the `local` block describing this machine
   └── production.yaml # the "production" environment (the default name)
   ```

1. Pull that environment's database into this project, or push this project's database to it:

   ```bash
   bin/sync-tool pull production
   bin/sync-tool push production
   ```

Called with no arguments on a terminal, `bin/sync-tool` offers every sync it can find:

```text
 How should this be synchronized?:
  [0] pull from production
  [1] push to production
  [2] pull from staging
  [3] push to staging
 >
```

The picker only appears on a terminal. In a pipeline or with `--no-interaction`, the tool reports that configuration is missing, so CI uses the explicit forms below. All commands are in [Console commands](reference/commands.md).

## Sync with command line arguments

Most sync details can be given as arguments. This example runs [receiver mode](reference/sync-modes.md#receiver) (remote to local) with manual database credentials:

```bash
bin/sync-tool \
    --origin-host prod.example.com \
    --origin-user deploy \
    --origin-db-name remote_db \
    --origin-db-user db_user \
    --origin-db-password db_password \
    --target-db-name local_db \
    --target-db-user root \
    --target-db-password root
```

## Sync with a configuration file

For reusable setups, put the sync details in a YAML or JSON file and pass it with `-f`:

```bash
bin/sync-tool -f config.yaml
```

```yaml
# config.yaml
origin:
  host: prod.example.com
  user: deploy
  db:
    name: remote_db
    host: localhost
    user: db_user
    password: db_password
target:
  db:
    name: local_db
    host: localhost
    user: root
    password: root
```

<details>
<summary>The same configuration as JSON</summary>

```json
{
  "origin": {
    "host": "prod.example.com",
    "user": "deploy",
    "db": {
      "name": "remote_db",
      "host": "localhost",
      "user": "db_user",
      "password": "db_password"
    }
  },
  "target": {
    "db": {
      "name": "local_db",
      "host": "localhost",
      "user": "root",
      "password": "root"
    }
  }
}
```

</details>

Every key is listed in the [configuration reference](configuration/config-file.md).

## Sync with named hosts

Define hosts once in `~/.sync-tool/hosts.yaml` and reference them by name, without `-f`:

```bash
bin/sync-tool production local
```

How hosts and project environments are found is described in [Configuration discovery](configuration/discovery.md).

## Preview a sync with a dry run

Resolve the configuration and report the plan without exporting, transferring or importing anything:

```bash
bin/sync-tool -f config.yaml --dry-run
```

## Common options

| Option | Short | Description |
|--------|-------|-------------|
| `--config-file` | `-f` | Path to a configuration file |
| `--dry-run` | | Resolve and report the plan without exporting, transferring or importing |
| `--yes` | `-y` | Skip the confirmation prompt. A writing run without a terminal (CI, Deployer, cron) needs it |
| `--output` | | Output mode: `interactive`, `ci`, `json`, `quiet` |

All options are in the [CLI options](reference/cli.md).
