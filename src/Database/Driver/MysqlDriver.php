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
use KonradMichalik\SyncTool\Database\{ClientBinaries, DumpRequest, MysqlCommandBuilder, MysqlDefaultsFile, TableStatements};
use KonradMichalik\SyncTool\Enum\{AnonymizationStrategy, DatabaseSystem};
use KonradMichalik\SyncTool\Security\{SqlLiteral, TableName};
use KonradMichalik\SyncTool\Util\Pure;

use function array_map;
use function array_slice;
use function bin2hex;
use function count;
use function implode;
use function sprintf;

/**
 * MysqlDriver.
 *
 * @author Konrad Michalik <km@move-elevator.de>
 * @license GPL-3.0-or-later
 */
final readonly class MysqlDriver implements DatabaseDriver
{
    public function __construct(
        private MysqlCommandBuilder $commands = new MysqlCommandBuilder(),
        private MysqlDefaultsFile $defaultsFile = new MysqlDefaultsFile(),
        private TableStatements $tables = new TableStatements(),
        private ClientBinaries $binaries = new ClientBinaries(),
    ) {}

    public function system(): DatabaseSystem
    {
        return DatabaseSystem::MySQL;
    }

    public function credentialsContent(DatabaseConfig $db): string
    {
        return $this->defaultsFile->buildContent($db);
    }

    public function credentialsPath(): string
    {
        return $this->defaultsFile->generatePath();
    }

    public function dumpCommand(DumpRequest $request): string
    {
        $ignoreOptions = implode(' ', array_map(
            fn (string $table): string => $this->tables->ignoreTableOption($request->db->name, $table),
            $request->ignoreTables,
        ));

        return $this->commands->dumpCommand(
            $this->binaries->dump,
            $this->argument($request->credentialsPath),
            $this->commands->dumpOptions($request->where, $request->additionalOptions, $request->serverVersion),
            $request->db->name,
            $ignoreOptions,
            $request->exportTables,
            'gzip',
            $request->dumpFilePath,
        );
    }

    public function importCommand(DatabaseConfig $db, string $credentialsPath, string $filepath): string
    {
        return $this->commands->importCommand($this->binaries->client, $this->argument($credentialsPath), $db->name, 'gunzip', $filepath);
    }

    public function execCommand(DatabaseConfig $db, string $credentialsPath, string $sql): string
    {
        return $this->commands->execCommand($this->binaries->client, $this->argument($credentialsPath), $db->name, $sql);
    }

    public function versionQuery(): string
    {
        return 'SELECT VERSION();';
    }

    /**
     * mysqldump writes this as its very last line. `--skip-comments` in
     * `additional_dump_options` suppresses it, which is why the check it feeds is
     * switchable through `check_dump`.
     */
    public function dumpCompletionMarker(): string
    {
        return '-- Dump completed on';
    }

    /**
     * `mysql` already runs with the database selected.
     */
    public function listTablesSql(): string
    {
        return 'SHOW TABLES;';
    }

    public function listTablesMatchingSql(string $dbName, array $patterns): string
    {
        return $this->commands->showTablesMatchingSql($dbName, $patterns);
    }

    public function listTextColumnsSql(): string
    {
        return 'SELECT c.TABLE_NAME, c.COLUMN_NAME FROM information_schema.COLUMNS c'
            .' JOIN information_schema.TABLES t ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME'
            ." WHERE c.TABLE_SCHEMA = DATABASE() AND t.TABLE_TYPE = 'BASE TABLE'"
            ." AND c.DATA_TYPE IN ('char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext');";
    }

    public function parseColumnList(string $output): array
    {
        // `mysql -e` prints a tab-separated header row before the first result row.
        $columns = [];

        foreach (array_slice(Pure::outputLines($output), 1) as $line) {
            $parts = explode("\t", $line);

            if (2 === count($parts)) {
                $columns[] = [$parts[0], $parts[1]];
            }
        }

        return $columns;
    }

    public function parseTableList(string $output): array
    {
        // `mysql -e` prints a header row for every result set.
        $lines = Pure::outputLines($output);

        return array_slice($lines, 1);
    }

    public function dropTablesStatement(array $tables): ?string
    {
        return $this->tables->foreignKeyDisabledBatch(array_map($this->tables->dropStatement(...), $tables));
    }

    public function truncateTablesStatement(array $tables): ?string
    {
        return $this->tables->foreignKeyDisabledBatch(array_map($this->tables->truncateStatement(...), $tables));
    }

    /**
     * One transaction: `mysql -e` commits each UPDATE before a later one fails, so the
     * dropped connection has to roll them back (InnoDB only).
     */
    public function anonymizeStatements(array $rules, string $salt = ''): array
    {
        $statements = [];

        foreach ($rules as $rule) {
            $table = TableName::sanitize($rule->table);
            $column = TableName::sanitize($rule->column);

            $statements[] = sprintf('UPDATE %s SET %s = %s;', $table, $column, match ($rule->strategy) {
                AnonymizationStrategy::Nullify => 'NULL',
                AnonymizationStrategy::StaticValue => SqlLiteral::quote((string) $rule->value),
                AnonymizationStrategy::Hash => $this->md5($column, $salt),
                AnonymizationStrategy::Email => sprintf('CONCAT(%s, %s)', $this->md5($column, $salt), SqlLiteral::quote(AnonymizationStrategy::MASKED_MAIL_DOMAIN)),
                AnonymizationStrategy::FakeName => $this->fakeNameExpression($column),
                AnonymizationStrategy::FakePhone => $this->fakePhoneExpression($column),
            });
        }

        return [] === $statements ? [] : ['START TRANSACTION;', ...$statements, 'COMMIT;'];
    }

    public function unsupportedFeatures(SyncConfig $config, DatabaseConfig $db): array
    {
        return [];
    }

    /**
     * The salt travels as hex: no quote, backslash or sql_mode can change it, and
     * `LogSanitizer` masks it with one fixed pattern.
     */
    private function md5(string $column, string $salt): string
    {
        if ('' === $salt) {
            return sprintf('MD5(%s)', $column);
        }

        return sprintf('MD5(CONCAT(CONVERT(UNHEX(%s) USING utf8mb4), %s))', SqlLiteral::quote(bin2hex($salt)), $column);
    }

    /**
     * A deterministic index into `AnonymizationStrategy::FAKE_NAMES`, derived
     * from the first 32 bits of the existing value's MD5 the same way Hash
     * derives its own output from it: no primary key, no extra round trip.
     */
    private function fakeNameExpression(string $column): string
    {
        $names = implode(', ', array_map(SqlLiteral::quote(...), AnonymizationStrategy::FAKE_NAMES));

        return sprintf(
            'ELT(1 + (CONV(SUBSTRING(MD5(%s), 1, 8), 16, 10) MOD %d), %s)',
            $column,
            count(AnonymizationStrategy::FAKE_NAMES),
            $names,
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
            "CONCAT('+1-202-555-01', LPAD(CONV(SUBSTRING(MD5(%s), 1, 8), 16, 10) MOD 100, 2, '0'))",
            $column,
        );
    }

    private function argument(string $credentialsPath): string
    {
        return '--defaults-extra-file='.$credentialsPath;
    }
}
