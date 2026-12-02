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

use KonradMichalik\SyncTool\Config\{AnonymizationRule, DatabaseConfig, SyncConfig};
use KonradMichalik\SyncTool\Database\DumpRequest;
use KonradMichalik\SyncTool\Enum\DatabaseSystem;

/**
 * DatabaseDriver.
 *
 * @author Konrad Michalik <km@move-elevator.de>
 * @license GPL-3.0-or-later
 */
interface DatabaseDriver
{
    public function system(): DatabaseSystem;

    /**
     * Content of the credential file that keeps the password off the command line.
     */
    public function credentialsContent(DatabaseConfig $db): string;

    /**
     * Absolute path for a fresh credential file. Randomized, never reused.
     */
    public function credentialsPath(): string;

    public function dumpCommand(DumpRequest $request): string;

    public function importCommand(DatabaseConfig $db, string $credentialsPath, string $filepath): string;

    /**
     * The line this system's dump tool writes once it has finished. Its absence
     * from the end of a dump is what tells a truncated file apart from a complete
     * one, which a size check cannot do.
     */
    public function dumpCompletionMarker(): string;

    public function execCommand(DatabaseConfig $db, string $credentialsPath, string $sql): string;

    /**
     * The statement that reports this system's version as a bare number, rather
     * than the descriptive sentence some systems prepend it with.
     */
    public function versionQuery(): string;

    public function listTablesSql(): string;

    /**
     * One statement matching every given pattern at once. A configuration listing
     * ten `cache_*` style patterns cost ten round trips to the endpoint when each
     * one was asked separately.
     *
     * @param non-empty-list<string> $patterns SQL LIKE patterns, `%` already substituted for `*`
     */
    public function listTablesMatchingSql(string $dbName, array $patterns): string;

    /**
     * Table names from the raw client output of listTablesSql()/listTablesMatchingSql().
     *
     * @return list<string>
     */
    public function parseTableList(string $output): array;

    /**
     * Table and column of every text column of the base tables of the selected
     * database (PostgreSQL: the `public` schema), views left out. Reads the schema
     * only, never a row, so the personal-column check sees no personal data.
     */
    public function listTextColumnsSql(): string;

    /**
     * @return list<array{string, string}> table and column from the raw client output of listTextColumnsSql()
     */
    public function parseColumnList(string $output): array;

    /**
     * One statement that drops all given tables, or null when there is nothing to drop.
     *
     * @param list<string> $tables
     */
    public function dropTablesStatement(array $tables): ?string;

    /**
     * @param list<string> $tables
     */
    public function truncateTablesStatement(array $tables): ?string;

    /**
     * The masking batch in the dialect of this system: one UPDATE per rule, plus the
     * transaction control a dialect needs to make the batch all-or-nothing.
     *
     * @param list<AnonymizationRule> $rules
     * @param string                  $salt  concatenated before hashing in `hash` and `email`, so a word list alone no longer recovers the values
     *
     * @return list<string>
     */
    public function anonymizeStatements(array $rules, string $salt = ''): array;

    /**
     * Configured features this driver cannot express, named as their config keys.
     * Sync refuses to run instead of silently ignoring them.
     *
     * @param DatabaseConfig $db the endpoint being acted on, since some keys are
     *                           configured per endpoint rather than per run
     *
     * @return list<string>
     */
    public function unsupportedFeatures(SyncConfig $config, DatabaseConfig $db): array;
}
