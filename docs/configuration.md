# Configuration

Every setting of php-sync-tool, given as command line arguments or in configuration files (YAML or JSON). Configuration files are validated against a JSON schema, so typos in keys are caught early.

| Page | What's inside |
|------|---------------|
| [Configuration discovery](configuration/discovery.md) | `~/.sync-tool/` and `.sync-tool/`, the `local` block, reserved names, resolution order; best for named environments (`pull`, `push`) and named hosts |
| [Configuration reference](configuration/config-file.md) | Every key of the configuration file, dump retention, common configurations, file formats; best for complex setups and CI/CD pipelines |
| [Authentication](configuration/authentication.md) | SSH agent, SSH key, password, host key verification, jump hosts |
| [Options](configuration/options.md) | Scripts, post-import SQL, logging, dump directory and retention, linked and protected hosts, backups, dump check, partial sync |
| [File synchronization](configuration/file-sync.md) | Syncing files alongside or instead of the database, rsync and SFTP differences |
| [PostgreSQL](configuration/postgresql.md) | Selecting PostgreSQL, requirements, differences from MySQL |
| [Data anonymization](configuration/anonymization.md) | Masking strategies, presets, the PII check, anonymizing an existing database |

One-off syncs, scripts and overrides are easiest with command line arguments, see the [CLI reference](reference/cli.md).
