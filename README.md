<div align="center">

![icon](icon.png)

# php-sync-tool

[![Tests](https://github.com/konradmichalik/php-sync-tool/actions/workflows/tests.yml/badge.svg)](https://github.com/konradmichalik/php-sync-tool/actions/workflows/tests.yml)
[![Packagist Version](https://img.shields.io/packagist/v/konradmichalik/php-sync-tool)](https://packagist.org/packages/konradmichalik/php-sync-tool)
[![License](https://img.shields.io/github/license/konradmichalik/php-sync-tool)](LICENSE)

</div>

Synchronize databases (and optionally files) between local and remote systems over
SSH/rsync/SFTP, with framework credential auto-detection for **TYPO3, Symfony, Drupal,
WordPress and Laravel**.

📖 **[Read the documentation](https://konradmichalik.github.io/php-sync-tool/)**

## ✨ Features

- Synchronize databases between local and remote systems
- MySQL, MariaDB and PostgreSQL
- Declarative data anonymization for GDPR-safe copies
- Named environments with `init`, `pull` and `push`
- Guards against overwriting the wrong database: confirmation prompt, protected
  hosts, and an optional backup of the target before the import
- Optional file synchronization over SSH/rsync/SFTP
- Framework credential auto-detection for TYPO3, Symfony, Drupal, WordPress and Laravel

## 🔥 Installation

### Requirements

- PHP 8.2 or higher
- `mysql` and `mysqldump` (or `psql` and `pg_dump` for [PostgreSQL](https://konradmichalik.github.io/php-sync-tool/configuration/postgresql)), plus `gzip` and `gunzip`, on the executing hosts
- `rsync` for fast transfers (optional, SFTP is used automatically if rsync is missing)
- `sshpass` only for password-based rsync
- SSH access to remote systems, for remote syncs

### Composer

```bash
composer require konradmichalik/php-sync-tool
```

The executable is then available at `vendor/bin/sync-tool`. The documentation writes it as `bin/sync-tool` for brevity.

### PHAR

For use outside a Composer project, for example on a deploy host or in CI, use the single-file `sync-tool.phar` build ([how to build it](CONTRIBUTING.md#build-the-phar)). It bundles all dependencies and only needs PHP 8.2+:

```bash
chmod +x sync-tool.phar
./sync-tool.phar --help
```

## 🚀 Quick start

```bash
bin/sync-tool init            # writes .sync-tool/ for this project
bin/sync-tool pull production # that environment's database into this project
```

Called with no arguments on a terminal, the tool offers every sync it finds and runs the one
you pick. See the [CLI Reference](https://konradmichalik.github.io/php-sync-tool/reference/cli)
for explicit configuration files, named hosts and the full option list.

## 📜 Predecessor

This tool succeeds the Python [`db-sync-tool`](https://github.com/konradmichalik/db-sync-tool).
Existing config files keep working unchanged, see
[Coming from db-sync-tool](https://konradmichalik.github.io/php-sync-tool/migration).

## 🧑‍💻 Contributing

Please have a look at [`CONTRIBUTING.md`](CONTRIBUTING.md).

## ⭐ License

This project is licensed under the [GPL-3.0-or-later](LICENSE) license.
