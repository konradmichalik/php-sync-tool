<?php

declare(strict_types=1);

/*
 * This file is part of the "php-sync-tool" Composer package.
 *
 * (c) 2026 Konrad Michalik <km@move-elevator.de>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KonradMichalik\SyncTool\Database\Driver;

use KonradMichalik\SyncTool\Config\{DatabaseConfig, SyncConfig};
use KonradMichalik\SyncTool\Database\{ClientBinaries, DumpRequest, PgpassFile};
use KonradMichalik\SyncTool\Enum\{AnonymizationStrategy, DatabaseSystem};
use KonradMichalik\SyncTool\Security\{Shell, SqlLiteral, TableName};
use KonradMichalik\SyncTool\Util\Pure;

use function array_map;
use function bin2hex;
use function count;
use function implode;
use function sprintf;
use function str_ends_with;

/**
 * PostgresDriver.
 *
 * @author Konrad Michalik <km@move-elevator.de>
 * @license GPL-3.0-or-later
 */
final readonly class PostgresDriver implements DatabaseDriver
{
    public function __construct(
        private PgpassFile $pgpass = new PgpassFile(),
        private ClientBinaries $binaries = new ClientBinaries('psql', 'pg_dump'),
    ) {}

    public function system(): DatabaseSystem
    {
        return DatabaseSystem::PostgreSQL;
    }

    public function credentialsContent(DatabaseConfig $db): string
    {
        return $this->pgpass->buildContent($db);
    }

    public function credentialsPath(): string
    {
        return $this->pgpass->generatePath();
    }

    /**
     * `--clean --if-exists` makes the import idempotent, which is what mysqldump's
     * default `DROP TABLE IF EXISTS` prologue provides on the MySQL side.
     */
    public function dumpCommand(DumpRequest $request): string
    {
        $tables = '';
        foreach ($request->exportTables as $table) {
            $tables .= ' -t '.Shell::quote($table);
        }
        foreach ($request->ignoreTables as $table) {
            $tables .= ' -T '.Shell::quote($table);
        }

        return Shell::strictPipe(
            $this->environment($request->credentialsPath)
                .$this->binaries->dump.' --no-owner --no-privileges --clean --if-exists'
                .$this->connection($request->db)
                .$tables,
            Shell::underPrivateUmask('gzip > '.Shell::quote($request->dumpFilePath.'.gz')),
        );
    }

    public function importCommand(DatabaseConfig $db, string $credentialsPath, string $filepath): string
    {
        $psql = $this->environment($credentialsPath).$this->binaries->client.' -v ON_ERROR_STOP=1 --single-transaction -q'.$this->connection($db);
        $safeFilepath = Shell::quote($filepath);

        if (str_ends_with($filepath, '.gz')) {
            return Shell::strictPipe('gunzip -c '.$safeFilepath, $psql.' > /dev/null');
        }

        return $psql.' < '.$safeFilepath;
    }

    /**
     * pg_dump closes a plain-format dump with this line, wrapped in the `--`
     * rules that make it a comment block, so it is near the end rather than on
     * the very last line.
     */
    public function dumpCompletionMarker(): string
    {
        return '-- PostgreSQL database dump complete';
    }

    public function execCommand(DatabaseConfig $db, string $credentialsPath, string $sql): string
    {
        return $this->environment($credentialsPath)
            .$this->binaries->client.' -v ON_ERROR_STOP=1 -t -A'
            .$this->connection($db)
            .' -c '.Shell::quote($sql);
    }

    /**
     * `SELECT VERSION();` reads like "PostgreSQL 15.4 on x86_64-pc-linux-gnu,
     * compiled by …", which never matches a version number anchored at the start
     * of the line. `SHOW server_version;` reports the bare number instead.
     */
    public function versionQuery(): string
    {
        return 'SHOW server_version;';
    }

    public function listTablesSql(): string
    {
        return "SELECT tablename FROM pg_tables WHERE schemaname = 'public';";
    }

    public function listTablesMatchingSql(string $dbName, array $patterns): string
    {
        $conditions = implode(' OR ', array_map(
            static fn (string $pattern): string => 'tablename LIKE '.SqlLiteral::quote($pattern),
            $patterns,
        ));

        return sprintf(
            "SELECT tablename FROM pg_tables WHERE schemaname = 'public' AND (%s) ORDER BY tablename;",
            $conditions,
        );
    }

    public function listTextColumnsSql(): string
    {
        return 'SELECT c.table_name, c.column_name FROM information_schema.columns c'
            .' JOIN information_schema.tables t ON t.table_schema = c.table_schema AND t.table_name = c.table_name'
            ." WHERE c.table_schema = 'public' AND t.table_type = 'BASE TABLE'"
            ." AND c.data_type IN ('character varying', 'character', 'text');";
    }

    public function parseColumnList(string $output): array
    {
        // `psql -t -A` prints `table|column`, one pair per line, no header.
        $columns = [];

        foreach (Pure::outputLines($output) as $line) {
            $parts = explode('|', $line);

            if (2 === count($parts)) {
                $columns[] = [$parts[0], $parts[1]];
            }
        }

        return $columns;
    }

    public function parseTableList(string $output): array
    {
        // `psql -t -A` prints one bare value per line, no header.
        return Pure::outputLines($output);
    }

    public function dropTablesStatement(array $tables): ?string
    {
        if ([] === $tables) {
            return null;
        }

        return sprintf('DROP TABLE IF EXISTS %s CASCADE;', $this->validatedList($tables));
    }

    public function truncateTablesStatement(array $tables): ?string
    {
        if ([] === $tables) {
            return null;
        }

        return sprintf('TRUNCATE TABLE %s RESTART IDENTITY CASCADE;', $this->validatedList($tables));
    }

    public function anonymizeStatements(array $rules, string $salt = ''): array
    {
        $statements = [];

        foreach ($rules as $rule) {
            $table = TableName::sanitizePostgres($rule->table);
            $column = TableName::sanitizePostgres($rule->column);

            $statements[] = sprintf('UPDATE %s SET %s = %s;', $table, $column, match ($rule->strategy) {
                AnonymizationStrategy::Nullify => 'NULL',
                AnonymizationStrategy::StaticValue => SqlLiteral::quote((string) $rule->value),
                AnonymizationStrategy::Hash => $this->md5($column, $salt),
                AnonymizationStrategy::Email => sprintf('%s || %s', $this->md5($column, $salt), SqlLiteral::quote(AnonymizationStrategy::MASKED_MAIL_DOMAIN)),
                AnonymizationStrategy::FakeName => $this->fakeNameExpression($column),
                AnonymizationStrategy::FakePhone => $this->fakePhoneExpression($column),
            });
        }

        return $statements;
    }

    public function unsupportedFeatures(SyncConfig $config, DatabaseConfig $db): array
    {
        $unsupported = [];

        if ('' !== $config->where) {
            $unsupported[] = 'where';
        }

        if ('' !== $config->additionalDumpOptions) {
            $unsupported[] = 'additional_dump_options';
        }

        // The ssl_* keys configure a MySQL client. Ignoring them here could leave
        // a connection unencrypted that the configuration says is protected, so
        // the run stops instead. psql takes its TLS settings from the environment.
        if ($db->hasTlsSettings()) {
            $unsupported[] = 'db.ssl_*';
        }

        return $unsupported;
    }

    private function md5(string $column, string $salt): string
    {
        if ('' === $salt) {
            return sprintf('md5(%s)', $column);
        }

        return sprintf("md5(convert_from(decode(%s, 'hex'), 'UTF8') || %s)", SqlLiteral::quote(bin2hex($salt)), $column);
    }

    /**
     * A deterministic index into `AnonymizationStrategy::FAKE_NAMES`, derived
     * from the existing value's md5 the same way Hash derives its own output
     * from it: no primary key, no extra round trip. `bit(64)` matches the 16
     * hex characters taken from the digest, and the cast to `bigint` (rather
     * than a 32-bit `int`) keeps `abs()` from ever hitting that type's one
     * unrepresentable magnitude.
     */
    private function fakeNameExpression(string $column): string
    {
        $names = implode(', ', array_map(SqlLiteral::quote(...), AnonymizationStrategy::FAKE_NAMES));

        return sprintf(
            "(ARRAY[%s])[1 + (abs(('x' || substr(md5(%s), 1, 16))::bit(64)::bigint) %% %d)]",
            $names,
            $column,
            count(AnonymizationStrategy::FAKE_NAMES),
        );
    }

    /**
     * `555-0100` through `555-0199` is the line-number range the North
     * American Numbering Plan reserves for fiction; unlike the rest of the
     * `555` exchange, it is guaranteed never assigned to a real subscriber.
     * `202` (Washington, D.C.) is any valid, unremarkable area code — the
     * guarantee comes from the reserved line-number range, not from it.
     */
    private function fakePhoneExpression(string $column): string
    {
        return sprintf(
            "'+1-202-555-01' || lpad((abs(('x' || substr(md5(%s), 1, 16))::bit(64)::bigint) %% 100)::text, 2, '0')",
            $column,
        );
    }

    /**
     * Identifiers go in unquoted, so PostgreSQL folds them to lowercase.
     *
     * @param list<string> $tables
     */
    private function validatedList(array $tables): string
    {
        return implode(', ', array_map(
            TableName::validate(...),
            $tables,
        ));
    }

    private function environment(string $credentialsPath): string
    {
        return 'PGPASSFILE='.Shell::quote($credentialsPath).' ';
    }

    private function connection(DatabaseConfig $db): string
    {
        return ' -h '.Shell::quote('' !== $db->host ? $db->host : PgpassFile::DEFAULT_HOST)
            .' -p '.(0 !== $db->port ? $db->port : PgpassFile::DEFAULT_PORT)
            .' -U '.Shell::quote($db->user)
            .' -d '.Shell::quote($db->name);
    }
}
