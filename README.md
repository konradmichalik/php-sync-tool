<div align="center">

![icon](icon.png)

# php-sync-tool

[![Tests](https://github.com/konradmichalik/php-sync-tool/actions/workflows/tests.yml/badge.svg)](https://github.com/konradmichalik/php-sync-tool/actions/workflows/tests.yml) [![Packagist Version](https://img.shields.io/packagist/v/konradmichalik/php-sync-tool)](https://packagist.org/packages/konradmichalik/php-sync-tool) [![License](https://img.shields.io/github/license/konradmichalik/php-sync-tool)](LICENSE.md)

</div>

Synchronize databases (and optionally files) between local and remote systems over SSH/rsync/SFTP, with framework credential auto-detection for **TYPO3, Symfony, Drupal, WordPress and Laravel**.

📖 **[Read the documentation](https://konradmichalik.github.io/php-sync-tool/)**

## ✨ Features

- [**Database sync**](https://konradmichalik.github.io/php-sync-tool/reference/sync-modes) between local and remote systems for MySQL, MariaDB and [PostgreSQL](https://konradmichalik.github.io/php-sync-tool/configuration/postgresql), in nine modes chosen from the configuration, including a two-hop proxy
- [**Named environments**](https://konradmichalik.github.io/php-sync-tool/reference/commands) with `init`, `pull` and `push`
- [**Data anonymization**](https://konradmichalik.github.io/php-sync-tool/configuration/anonymization): declarative masking for GDPR-safe copies
- [**Overwrite guards**](https://konradmichalik.github.io/php-sync-tool/configuration/options#protect-host): confirmation prompt, protected hosts and an optional backup of the target before the import
- [**File synchronization**](https://konradmichalik.github.io/php-sync-tool/configuration/file-sync) over SSH, rsync or SFTP
- [**Credential auto-detection**](https://konradmichalik.github.io/php-sync-tool/usage) for TYPO3, Symfony, Drupal, WordPress and Laravel
- [**Scripts and logging**](https://konradmichalik.github.io/php-sync-tool/configuration/options): lifecycle scripts, post-import SQL, dump retention, plain or JSON logs

## 🔥 Installation

### Requirements

- PHP 8.2 or higher
- `mysql` and `mysqldump` (or `psql` and `pg_dump` for [PostgreSQL](https://konradmichalik.github.io/php-sync-tool/configuration/postgresql)), plus `gzip` and `gunzip`, on the executing hosts
- `rsync` for fast transfers (optional, SFTP is used automatically if rsync is missing; required for file sync between two local paths)
- `sshpass` only for password-based rsync
- SSH access to remote systems, for remote syncs

### Composer

```bash
composer require konradmichalik/php-sync-tool
```

The executable is then available at `vendor/bin/sync-tool`. The documentation writes it as `bin/sync-tool` for brevity.

### PHAR

For use outside a Composer project, for example on a deploy host or in CI, use the single-file `sync-tool.phar` build ([how to build it](CONTRIBUTING.md#build-the-phar)). It bundles all PHP dependencies; the client binaries listed above are still needed:

```bash
chmod +x sync-tool.phar
./sync-tool.phar --help
```

## 🚀 Quick start

```bash
bin/sync-tool init            # writes .sync-tool/ for this project
bin/sync-tool pull production # that environment's database into this project
```

Called with no arguments on a terminal, the tool offers every sync it finds and runs the one you pick. See the [CLI options](https://konradmichalik.github.io/php-sync-tool/reference/cli) for explicit configuration files, named hosts and the full option list.

## 🔗 Related

- [db-sync-tool](https://github.com/konradmichalik/db-sync-tool): the Python predecessor. Existing configuration files keep working, see [Coming from db-sync-tool](https://konradmichalik.github.io/php-sync-tool/migration).

## 📚 Documentation

| Chapter | What's inside |
|---------|---------------|
| [Usage](https://konradmichalik.github.io/php-sync-tool/usage) | Setting a project up, syncing by environment, arguments, configuration file or named hosts, dry runs, framework guides |
| [Configuration](https://konradmichalik.github.io/php-sync-tool/configuration) | Discovery, the configuration reference, authentication, options, file sync, PostgreSQL, anonymization |
| [Reference](https://konradmichalik.github.io/php-sync-tool/reference) | Console commands, CLI options and sync modes |
| [Migration](https://konradmichalik.github.io/php-sync-tool/migration) | Coming from the Python db-sync-tool: what is guaranteed, what differs |
| [Background](https://konradmichalik.github.io/php-sync-tool/background) | How a sync runs and which databases and frameworks are supported |

## 🧑‍💻 Contributing

Please have a look at [`CONTRIBUTING.md`](CONTRIBUTING.md).

## ⭐ License

This project is licensed under the [GPL-3.0-or-later](LICENSE.md) license.
