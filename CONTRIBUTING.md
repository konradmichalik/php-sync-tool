# Contributing

Thanks for considering a contribution to php-sync-tool. This page lists the commands you need; the [testing guide](docs/development/testing.md) explains the test suites in depth.

## Requirements

- PHP 8.2 or higher
- [Composer](https://getcomposer.org/)
- Docker with Compose, for the integration tests and the sync playground
- Node.js, for the documentation site
- [PHIVE](https://phar.io), for the PHAR build

## Preparation

```bash
git clone https://github.com/konradmichalik/php-sync-tool.git
cd php-sync-tool
composer install
```

## Run linters

```bash
composer lint   # composer-normalize, editorconfig and php-cs-fixer, dry run
composer fix    # apply all fixers
```

## Run static code analysis

```bash
composer sca    # PHPStan
```

## Run migrations

```bash
composer migration   # Rector
```

## Run tests

```bash
composer test               # unit tests
composer test:coverage      # unit tests with coverage
composer test:scenarios     # start the Docker stack, then run the integration tests
composer docker:down        # stop the Docker stack
```

| Page | What's inside |
|------|---------------|
| [Testing](docs/development/testing.md) | Unit and integration suites, the Docker stack, the full check before a release |

## Local sync playground

A ready-to-run Docker stack simulates a sync between two hosts (`www1` to `www2`) with separate MariaDB databases:

```bash
cd docker
docker compose up -d --build
docker compose exec www2 php /app/bin/sync-tool -f /app/docker/configs/receiver.yaml -y
docker compose exec db2 mariadb -udb -pdb db -N -e "SELECT COUNT(*) FROM person;"
```

See [`docker/README.md`](docker/README.md) for details. The integration suite (`composer test:integration`) drives this stack and is skipped when it is not running.

## Build the PHAR

The standalone PHAR is built with [Box](https://github.com/box-project/box), pinned via PHIVE:

```bash
phive install            # installs box into ./tools
composer build:phar      # writes build/sync-tool.phar
```

## Build the documentation

The pages in `docs/` are published as a VitePress site. `docs/development/` stays on GitHub and is not published.

```bash
npm install
npm run docs:dev     # also docs:build and docs:preview
```

## Submit a pull request

1. Create a branch from `main`.
1. Commit with `<type>: <description>`, where the type is one of `feat`, `fix`, `refactor`, `docs`, `test`, `chore`, `perf`, `ci`.
1. Open the pull request against `main`.

GitHub Actions runs `composer audit` and the unit tests on PHP 8.2 to 8.6, the integration tests against the Docker stack, coverage, lint and static analysis, and the documentation check.

When behaviour changes, update the affected documentation in the same pull request.
