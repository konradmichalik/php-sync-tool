[Docs](../README.md) › [Configuration](../configuration.md) › Configuration discovery

# Configuration discovery

When you do not pass `-f`, php-sync-tool resolves the configuration from named hosts and project environments.

## Directory Layout

```text
~/.sync-tool/
├── hosts.yaml       # Global host definitions (name → host config)
└── defaults.yaml    # Global defaults, merged into every config (optional)

<project>/.sync-tool/
├── defaults.yaml    # Project defaults, including the `local` block (optional)
├── prod.yaml        # A named environment ("prod")
└── staging.yaml     # A named environment ("staging")
```

## The `local` Block

`defaults.yaml` describes this machine once, under `local`:

```yaml
type: TYPO3
local:
  path: web/typo3conf/LocalConfiguration.php
  dump_dir: var/transfer/
```

`pull <name>` then means "that environment into `local`", and `push <name>` the reverse. An environment file only has to describe the remote side:

```yaml
# .sync-tool/prod.yaml
origin:
  host: prod.example.com
  user: deploy
  path: /var/www/prod/typo3conf/LocalConfiguration.php
```

An environment can equally be a host from `hosts.yaml`. Without a `local` block, `pull` and `push` refuse with a message naming the file to add it to.

## Reserved Names

An environment or host cannot be named after a [console command](../reference/commands.md) or one of Symfony's built-in commands `list`, `help` and `completion`. Any other first argument is understood as a name, so `bin/sync-tool production local` keeps working as documented.

The project `.sync-tool/` directory is searched from the current working directory upwards.

Where a `.sync-tool` directory is missing, the db-sync-tool name `.db-sync-tool` is read in its place and the tool says so. The two are never merged: with both present, `.sync-tool` wins and the tool names the one it ignored. See [Coming from db-sync-tool](../migration.md#what-is-guaranteed).

## Resolution Order

This order applies to `sync`. `pull` and `push` accept `-f` and `-o` but ignore them: they resolve the named environment directly, as described below.

1. **Explicit file**: `-f config.yaml` is loaded directly.
1. **Extra hosts**: `-o hosts.yaml` merges additional host definitions into the global set.
1. **Project config by name**: `bin/sync-tool prod` loads `.sync-tool/prod.yaml`.
1. **Host references**: `bin/sync-tool production local` resolves `production` and `local` as host names from `hosts.yaml`.
1. Otherwise an error is raised (no config found).

Global and project `defaults.yaml` are merged in before your named config, so shared settings can be defined once.

For `pull` and `push`, a named project config such as `prod.yaml` contributes only its `origin` block. Other settings in it, for example `target.anonymize` or `backup_before_import`, are not applied. Put them in `defaults.yaml`.
