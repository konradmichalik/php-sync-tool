[Docs](../README.md) › [Usage](../usage.md) › Drupal

# Drupal

php-sync-tool can automatically detect database credentials from [Drupal](https://www.drupal.org/) applications (>= v8.0).

## How It Works

Point `path` at the Drupal `settings.php`. The tool reads the `$databases['default']['default']` entry from the file directly. If the file is read but returns no content, it falls back to [`drush core-status`](https://www.drush.org/latest/commands/core_status/).

## Prerequisites

For the Drush fallback only:

- `drush` installed and accessible on the system where the Drupal site lives
- PHP CLI available

## Command Line

Example for [receiver mode](../reference/sync-modes.md#receiver):

```bash
bin/sync-tool \
    --type Drupal \
    --origin-host prod.example.com \
    --origin-user deploy \
    --origin-path /var/www/html/drupal/sites/default/settings.php \
    --target-path /var/www/local/drupal/sites/default/settings.php
```

## Configuration File

```yaml
# config.yaml
type: Drupal
origin:
  host: prod.example.com
  user: deploy
  path: /var/www/html/drupal/sites/default/settings.php
target:
  path: /var/www/local/drupal/sites/default/settings.php
```

## Complete Example

```yaml
type: Drupal
origin:
  name: Production
  host: 192.0.2.10
  user: ssh_deploy_user
  path: /var/www/html/drupal/sites/default/settings.php
target:
  path: /var/www/local/drupal/sites/default/settings.php
ignore_table:
  - cache_*
  - sessions
  - watchdog
  - flood
```
