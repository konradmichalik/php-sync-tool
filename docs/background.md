# Background

How php-sync-tool runs a sync, and which databases and frameworks it supports.

## How a sync runs

1. **Resolve configuration**: origin and target are read from a config file, host definitions, or CLI arguments.
1. **Detect credentials**: for a supported framework, database credentials are parsed from its config file (locally or over SSH).
1. **Export**: a gzip-compressed `mysqldump` (or `pg_dump` for PostgreSQL) is created on the origin system.
1. **Transfer**: the dump is moved via rsync (or SFTP fallback, or a local proxy).
1. **Import**: the dump is imported on the target system.
1. **Finalize**: post-import SQL runs, lifecycle scripts fire, and temporary files and credential files are cleaned up.

## Supported systems

| System | Versions | Credentials read from |
|--------|----------|-----------------------|
| MySQL | >= 5.5 | |
| MariaDB | >= 10.0 | |
| [PostgreSQL](configuration/postgresql.md) | | |
| [TYPO3](usage/typo3.md) | 7.6 to 12.x | `LocalConfiguration.php`, `AdditionalConfiguration.php` or `.env` |
| [TYPO3](usage/typo3.md) | >= 13 | `config/system/settings.php`, `additional.php` or `.env` |
| [Symfony](usage/symfony.md) | >= 3.4 | `.env` (`DATABASE_URL`) |
| [Symfony](usage/symfony.md) | 2.8 | `parameters.yml` |
| [Drupal](usage/drupal.md) | >= 8.0 | `settings.php`, with Drush as fallback |
| [WordPress](usage/wordpress.md) | >= 5.0 | `wp-config.php` |
| [Laravel](usage/laravel.md) | >= 4.0 | `.env` |

The database system decides the dump and import binaries (`mysqldump` and `mysql`, or `pg_dump` and `psql`). Nine [sync modes](reference/sync-modes.md) are chosen automatically from which endpoints are remote.
