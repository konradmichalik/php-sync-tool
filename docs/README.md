---
layout: home

hero:
  name: php-sync-tool
  text: Database & File Synchronization for PHP
  tagline: Sync MySQL, MariaDB or PostgreSQL databases and files between systems over SSH/rsync/SFTP — with automatic framework credential detection
  image:
    src: /logo.png
    alt: php-sync-tool
  actions:
    - theme: brand
      text: Get Started
      link: /background
    - theme: alt
      text: View on GitHub
      link: https://github.com/konradmichalik/php-sync-tool

features:
  - icon: 🔄
    title: Database Sync
    details: Synchronize MySQL, MariaDB or PostgreSQL databases between local and remote systems in nine modes (receiver, sender, proxy, dump, import, sync).
    link: /reference/sync-modes
  - icon: 🔐
    title: Auto Credential Detection
    details: Automatically extract database credentials from TYPO3, Symfony, Drupal, WordPress, and Laravel — no manual DB config needed.
    link: /background
  - icon: 📁
    title: File Synchronization
    details: Sync files alongside (or instead of) the database with --with-files / --files-only, including exclude patterns.
    link: /configuration/file-sync
  - icon: 📦
    title: Composer or PHAR
    details: Install via Composer as a library dependency, or ship the single-file PHAR. PHP 8.2+, using the database and transfer tools already on your hosts.
    link: https://github.com/konradmichalik/php-sync-tool#-installation
  - icon: 🛡️
    title: Secure by Default
    details: SSH host-key verification is enforced, credentials are masked in logs, and protected hosts guard against accidental overwrites.
    link: /configuration/authentication
  - icon: ⚡
    title: Fast Transfers
    details: gzip-compressed mysqldump with rsync transfer by default, automatic SFTP fallback, and two-hop proxy for isolated networks.
    link: /configuration/options
---

## Quick Example

```bash
# Install via Composer
composer require konradmichalik/php-sync-tool

# Sync a database from production to local using a config file
bin/sync-tool -f config.yaml
```

## Supported Frameworks

Point `path` at a framework's config file and credentials are detected automatically:

| Framework | Version | Config File |
|-----------|---------|-------------|
| [TYPO3](usage/typo3.md) | 7.6 – 12.x | `LocalConfiguration.php` / `AdditionalConfiguration.php` or `.env` |
| [TYPO3](usage/typo3.md) | ≥ 13 | `config/system/settings.php` / `additional.php` or `.env` |
| [Symfony](usage/symfony.md) | ≥ 3.4 | `.env` (`DATABASE_URL`) |
| [Symfony](usage/symfony.md) | ≤ 2.8 | `parameters.yml` |
| [Drupal](usage/drupal.md) | ≥ 8.0 | `settings.php` (via drush) |
| [WordPress](usage/wordpress.md) | ≥ 5.0 | `wp-config.php` |
| [Laravel](usage/laravel.md) | ≥ 4.0 | `.env` |

## About This Project

php-sync-tool exists so that copying a database between environments is a
one-line command that runs on the PHP already installed on your build and
deploy hosts. It integrates with Composer-based projects, reads credentials
straight out of your framework's configuration, and refuses to overwrite a
target you did not mean to touch.

It succeeds the Python [`db-sync-tool`](https://github.com/konradmichalik/db-sync-tool)
by the same author. Existing config files keep working:
[Coming from db-sync-tool](migration.md) covers the move.
