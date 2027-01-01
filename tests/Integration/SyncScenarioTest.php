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

namespace KonradMichalik\SyncTool\Tests\Integration;

use PHPUnit\Framework\Attributes\{DataProvider, Test};
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

use function sprintf;
use function trim;

/**
 * SyncScenarioTest.
 *
 * @author Konrad Michalik <km@move-elevator.de>
 * @license GPL-3.0-or-later
 */
final class SyncScenarioTest extends TestCase
{
    private const string COMPOSE_DIR = __DIR__.'/../../docker';

    protected function setUp(): void
    {
        if (!$this->isStackRunning()) {
            self::markTestSkipped('Docker stack is not running. Start it with: cd docker && docker compose up -d --build');
        }
    }

    #[Test]
    public function receiverSyncCopiesAllRowsFromOriginToTarget(): void
    {
        $this->resetDatabases();

        self::assertSame(3, $this->rowCount('db1'), 'origin should start with 3 rows');
        self::assertSame(0, $this->rowCount('db2'), 'target should start empty');

        $result = $this->compose([
            'exec', '-T', 'www2',
            'php', '/app/bin/sync-tool', '-f', '/app/docker/configs/receiver.yaml', '-y',
        ]);

        self::assertTrue($result->isSuccessful(), $result->getErrorOutput().$result->getOutput());
        self::assertSame(3, $this->rowCount('db2'), 'target should hold the origin rows after sync');
    }

    #[Test]
    public function senderSyncPushesAllRowsToRemoteTarget(): void
    {
        $this->resetDatabases();

        $result = $this->runSyncTool('www1', 'sender.yaml');

        self::assertTrue($result->isSuccessful(), $result->getErrorOutput().$result->getOutput());
        self::assertSame(3, $this->rowCount('db2'));
    }

    #[Test]
    public function proxySyncTransfersBetweenTwoRemoteHosts(): void
    {
        $this->resetDatabases();

        $result = $this->runSyncTool('proxy', 'proxy.yaml');

        self::assertTrue($result->isSuccessful(), $result->getErrorOutput().$result->getOutput());
        self::assertSame(3, $this->rowCount('db2'));
    }

    #[Test]
    public function receiverSyncViaSftpFallbackCopiesAllRows(): void
    {
        $this->resetDatabases();

        $result = $this->runSyncTool('www2', 'receiver.yaml', ['--no-rsync']);

        self::assertTrue($result->isSuccessful(), $result->getErrorOutput().$result->getOutput());
        self::assertSame(3, $this->rowCount('db2'));
    }

    #[Test]
    public function clearDatabaseDropsOrphanTablesBeforeImport(): void
    {
        $this->resetDatabases();
        $this->mysql('db2', 'CREATE TABLE orphan (id INT);');
        self::assertSame(1, $this->tableCount('db2', 'orphan'), 'orphan table should exist before sync');

        $result = $this->runSyncTool('www2', 'receiver.yaml', ['--clear-database']);

        self::assertTrue($result->isSuccessful(), $result->getErrorOutput().$result->getOutput());
        self::assertSame(3, $this->rowCount('db2'));
        self::assertSame(0, $this->tableCount('db2', 'orphan'), 'orphan table should be dropped by --clear-database');
    }

    #[Test]
    public function autoDetectsWordpressCredentialsFromConfigFile(): void
    {
        $this->resetDatabases();

        $result = $this->runSyncTool('www2', 'autodetect.yaml');

        self::assertTrue($result->isSuccessful(), $result->getErrorOutput().$result->getOutput());
        self::assertSame(3, $this->rowCount('db2'), 'credentials extracted from wp-config.php should drive a working sync');
    }

    #[Test]
    public function postSqlRunsAfterImport(): void
    {
        $this->resetDatabases();

        $result = $this->runSyncTool('www2', 'postsql.yaml');

        self::assertTrue($result->isSuccessful(), $result->getErrorOutput().$result->getOutput());
        self::assertSame(4, $this->rowCount('db2'), 'post_sql INSERT adds one row on top of the 3 imported');
    }

    #[Test]
    public function whereClauseLimitsExportedRows(): void
    {
        $this->resetDatabases();

        $result = $this->runSyncTool('www2', 'receiver.yaml', ['--where=id <= 2']);

        self::assertTrue($result->isSuccessful(), $result->getErrorOutput().$result->getOutput());
        self::assertSame(2, $this->rowCount('db2'), 'only rows matching the WHERE clause are transferred');
    }

    #[Test]
    public function keepDumpSkipsTheImport(): void
    {
        $this->resetDatabases();

        $result = $this->runSyncTool('www2', 'receiver.yaml', ['--keep-dump']);

        self::assertTrue($result->isSuccessful(), $result->getErrorOutput().$result->getOutput());
        self::assertSame(0, $this->rowCount('db2'), 'keep-dump creates the dump but skips the import');
    }

    #[Test]
    public function withFilesSyncsDatabaseAndTransfersFile(): void
    {
        $this->resetDatabases();
        $this->compose(['exec', '-T', 'www2', 'rm', '-f', '/tmp/synced-file.txt']);

        $result = $this->runSyncTool('www2', 'withfiles.yaml', ['--with-files']);

        self::assertTrue($result->isSuccessful(), $result->getErrorOutput().$result->getOutput());
        self::assertSame(3, $this->rowCount('db2'), 'database still syncs alongside files');
        $transferred = $this->compose(['exec', '-T', 'www2', 'cat', '/tmp/synced-file.txt'])->getOutput();
        self::assertStringContainsString('php-sync-tool-file-transfer-ok', $transferred);
    }

    #[Test]
    public function sftpFallbackSyncsADirectoryRecursivelyWhileRespectingExcludes(): void
    {
        $this->resetDatabases();
        $this->compose(['exec', '-T', 'www2', 'rm', '-rf', '/tmp/synced-dir']);

        $result = $this->runSyncTool('www2', 'sftp-files.yaml', ['--no-rsync', '--with-files']);

        self::assertTrue($result->isSuccessful(), $result->getErrorOutput().$result->getOutput());
        self::assertSame(3, $this->rowCount('db2'), 'database still syncs alongside files');

        $kept = $this->compose(['exec', '-T', 'www2', 'cat', '/tmp/synced-dir/keep.txt'])->getOutput();
        self::assertStringContainsString('php-sync-tool-sftp-dir-keep', $kept);

        $nested = $this->compose(['exec', '-T', 'www2', 'cat', '/tmp/synced-dir/nested/keep-nested.txt'])->getOutput();
        self::assertStringContainsString('php-sync-tool-sftp-dir-keep-nested', $nested);

        $excluded = $this->compose(['exec', '-T', 'www2', 'test', '-f', '/tmp/synced-dir/skip.log']);
        self::assertFalse($excluded->isSuccessful(), 'the excluded *.log file must not have been transferred');
    }

    #[Test]
    public function importFileLoadsAnExistingDumpIntoTheTarget(): void
    {
        $this->resetDatabases();

        $result = $this->runSyncTool('www2', 'importfile.yaml', ['--import-file=/app/docker/fixtures/seed.sql']);

        self::assertTrue($result->isSuccessful(), $result->getErrorOutput().$result->getOutput());
        self::assertSame(2, $this->rowCount('db2'), 'the two rows from the seed dump are imported');
    }

    #[Test]
    #[DataProvider('frameworkConfigs')]
    public function autoDetectsCredentialsForFramework(string $config): void
    {
        $this->resetDatabases();

        $result = $this->runSyncTool('www2', $config);

        self::assertTrue($result->isSuccessful(), $result->getErrorOutput().$result->getOutput());
        self::assertSame(3, $this->rowCount('db2'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function frameworkConfigs(): iterable
    {
        yield 'symfony (DATABASE_URL)' => ['framework-symfony.yaml'];
        yield 'typo3 (LocalConfiguration.php)' => ['framework-typo3.yaml'];
        yield 'drupal (settings.php)' => ['framework-drupal.yaml'];
        yield 'laravel (.env)' => ['framework-laravel.yaml'];
    }

    #[Test]
    public function truncateTablesEmptiesConfiguredTablesBeforeImport(): void
    {
        $this->resetDatabases();
        $this->mysql('db2', 'DROP TABLE IF EXISTS legacy; CREATE TABLE legacy (id INT); INSERT INTO legacy VALUES (1),(2);');
        // Two tables the wildcard has to find, and one it must not touch.
        $this->mysql('db2', 'DROP TABLE IF EXISTS cache_a, cache_b, keep_me;');
        $this->mysql('db2', 'CREATE TABLE cache_a (id INT); INSERT INTO cache_a VALUES (1),(2);');
        $this->mysql('db2', 'CREATE TABLE cache_b (id INT); INSERT INTO cache_b VALUES (1);');
        $this->mysql('db2', 'CREATE TABLE keep_me (id INT); INSERT INTO keep_me VALUES (1),(2),(3);');
        self::assertSame(2, $this->rowCountOf('db2', 'legacy'), 'legacy should hold rows before the sync');

        $result = $this->runSyncTool('www2', 'truncate.yaml');

        self::assertTrue($result->isSuccessful(), $result->getErrorOutput().$result->getOutput());
        self::assertSame(3, $this->rowCountOf('db2', 'person'), 'person is imported from the origin');
        self::assertSame(0, $this->rowCountOf('db2', 'legacy'), 'legacy is truncated before the import');
        self::assertSame(0, $this->rowCountOf('db2', 'cache_a'), 'the wildcard expands against the target');
        self::assertSame(0, $this->rowCountOf('db2', 'cache_b'));
        self::assertSame(3, $this->rowCountOf('db2', 'keep_me'), 'a table outside the pattern is left alone');
    }

    #[Test]
    public function jumpHostSyncReachesIsolatedOriginViaBastion(): void
    {
        $seed = 'DROP TABLE IF EXISTS person; CREATE TABLE person (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(255)); INSERT INTO person (name) VALUES ("Alice"),("Bob"),("Carol");';
        $this->mysql('db3', $seed);
        $this->mysql('db2', 'DROP TABLE IF EXISTS person; CREATE TABLE person (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(255));');

        $result = $this->runSyncTool('www2', 'jumphost.yaml');

        self::assertTrue($result->isSuccessful(), $result->getErrorOutput().$result->getOutput());
        self::assertSame(3, $this->rowCount('db2'), 'origin reached only via the bastion still syncs');
    }

    #[Test]
    public function ignoreTablesWildcardExcludesMatchingTables(): void
    {
        $this->resetDatabases();
        $this->mysql('db1', 'CREATE TABLE cache_a (id INT); CREATE TABLE cache_b (id INT); INSERT INTO cache_a VALUES (1);');

        $result = $this->runSyncTool('www2', 'ignore-wildcard.yaml');

        self::assertTrue($result->isSuccessful(), $result->getErrorOutput().$result->getOutput());
        self::assertSame(3, $this->rowCountOf('db2', 'person'), 'person is synced');
        self::assertSame(0, $this->tableCount('db2', 'cache_a'), 'cache_* tables are excluded from the dump');
        self::assertSame(0, $this->tableCount('db2', 'cache_b'), 'cache_* tables are excluded from the dump');
    }

    #[Test]
    public function postgresReceiverSyncCopiesAllRowsFromOriginToTarget(): void
    {
        $this->postgres('pgdb2', 'TRUNCATE TABLE person;');
        self::assertSame(0, $this->postgresRowCount('pgdb2', 'person'), 'target starts empty');

        $result = $this->runSyncTool('www2', 'postgres.yaml');

        self::assertTrue($result->isSuccessful(), $result->getOutput().$result->getErrorOutput());
        self::assertSame(3, $this->postgresRowCount('pgdb2', 'person'));
    }

    /** PostgreSQL keeps a quoted `"realName"` in its exact case, so the masking has to quote its identifiers. */
    #[Test]
    public function postgresMaskingReachesAMixedCaseColumn(): void
    {
        $this->postgres('pgdb1', 'DROP TABLE IF EXISTS pq_users; CREATE TABLE pq_users (uid int, "realName" varchar(80) NOT NULL DEFAULT \'\', email varchar(255)); INSERT INTO pq_users VALUES (1, \'Ada Admin\', \'ada@example.com\');');

        try {
            $result = $this->runSyncTool('www2', 'postgres-anonymize.yaml');
            self::assertTrue($result->isSuccessful(), $result->getOutput().$result->getErrorOutput());

            $row = trim($this->postgres('pgdb2', 'SELECT "realName", email FROM pq_users', ['-t', '-A', '-F', '|']));
            self::assertMatchesRegularExpression('#^Redacted\|[0-9a-f]{32}@example\.invalid$#', $row, 'both columns are masked, the mixed-case one included');
        } finally {
            $this->postgres('pgdb1', 'DROP TABLE IF EXISTS pq_users');
            $this->postgres('pgdb2', 'DROP TABLE IF EXISTS pq_users');
        }
    }

    /**
     * The deployer bridge steers the file target from the outside, because the
     * path carries the feature branch and is not known when the config is written.
     */
    #[Test]
    public function theFileTargetCanBeOverriddenFromTheCommandLine(): void
    {
        $this->compose(['exec', '-T', 'www2', 'rm', '-f', '/tmp/synced-file.txt', '/tmp/steered-file.txt']);

        $result = $this->runSyncTool('www2', 'withfiles.yaml', ['--files-only', '--files-target', '/tmp/steered-file.txt']);

        self::assertTrue($result->isSuccessful(), $result->getErrorOutput().$result->getOutput());
        $transferred = $this->compose(['exec', '-T', 'www2', 'cat', '/tmp/steered-file.txt'])->getOutput();
        self::assertStringContainsString('php-sync-tool-file-transfer-ok', $transferred);
        $configured = $this->compose(['exec', '-T', 'www2', 'test', '-e', '/tmp/synced-file.txt']);
        self::assertFalse($configured->isSuccessful(), 'the configured target is replaced, not written as well');
    }

    /**
     * The safety copy has to be a real, non-empty dump of the target, written
     * before the import replaces the data it holds.
     */
    #[Test]
    public function theTargetIsBackedUpBeforeTheImport(): void
    {
        $this->resetDatabases();
        $this->compose(['exec', '-T', 'www2', 'sh', '-c', 'rm -f /tmp/sync-tool_backup_*']);
        $this->mysql('db2', 'DROP TABLE IF EXISTS gone_after_import; CREATE TABLE gone_after_import (id INT); INSERT INTO gone_after_import VALUES (1);');

        $result = $this->runSyncTool('www2', 'receiver.yaml', ['--backup-before-import', '--clear-database']);

        self::assertTrue($result->isSuccessful(), $result->getOutput().$result->getErrorOutput());
        self::assertSame(3, $this->rowCount('db2'), 'the sync itself still runs');

        $backup = $this->compose(['exec', '-T', 'www2', 'sh', '-c', 'ls -S /tmp/sync-tool_backup_*.gz | head -1']);
        $file = trim($backup->getOutput());
        self::assertNotSame('', $file, 'a backup file is left behind on the target');

        $contents = $this->compose(['exec', '-T', 'www2', 'sh', '-c', 'gunzip -c '.$file]);
        self::assertStringContainsString('gone_after_import', $contents->getOutput(), 'it holds the target as it was before the import');
    }

    /**
     * Auto-detection decides the database system, not just the credentials: a
     * framework file naming a PostgreSQL driver has to reach for `pg_dump`, on
     * the PostgreSQL default port, without a `db` block on that endpoint.
     */
    #[Test]
    public function autoDetectionReadsThePostgresDriverFromTheFrameworkConfig(): void
    {
        $this->postgres('pgdb2', 'TRUNCATE TABLE person;');
        self::assertSame(0, $this->postgresRowCount('pgdb2', 'person'), 'target starts empty');

        $result = $this->runSyncTool('www2', 'framework-typo3-postgres.yaml', ['-vv']);

        self::assertTrue($result->isSuccessful(), $result->getOutput().$result->getErrorOutput());
        $log = $result->getOutput().$result->getErrorOutput();
        self::assertStringContainsString('pg_dump ', $log);
        self::assertStringNotContainsString('mysqldump ', $log);
        self::assertSame(3, $this->postgresRowCount('pgdb2', 'person'));
    }

    /**
     * MariaDB 11 deprecated the `mysqldump` and `mysql` symlinks. `db.type:
     * mariadb` has to reach for `mariadb-dump` and `mariadb` instead, and the
     * result has to be the same sync.
     */
    #[Test]
    public function aMariadbEndpointSyncsThroughTheMariadbBinaries(): void
    {
        $result = $this->runSyncTool('www2', 'mariadb.yaml', ['-vv']);

        self::assertTrue($result->isSuccessful(), $result->getOutput().$result->getErrorOutput());

        $log = $result->getOutput().$result->getErrorOutput();
        self::assertStringContainsString('mariadb-dump ', $log);
        self::assertStringNotContainsString('mysqldump ', $log);
        self::assertSame(3, $this->rowCount('db2'));
    }

    #[Test]
    public function anonymizationReplacesEveryConfiguredColumnAfterTheImport(): void
    {
        $result = $this->runSyncTool('www2', 'anonymize.yaml');
        self::assertTrue($result->isSuccessful(), $result->getOutput().$result->getErrorOutput());

        $row = $this->mysqlRow('db2', "SELECT email, password, display_name, notes FROM account WHERE email LIKE '%@example.invalid' LIMIT 1");

        self::assertMatchesRegularExpression('#^[0-9a-f]{32}@example\\.invalid$#', $row[0], 'email is hashed into the reserved domain');
        self::assertMatchesRegularExpression('#^[0-9a-f]{32}$#', $row[1], 'password is hashed');
        self::assertSame('Redacted', $row[2], 'display name is the configured static value');
        self::assertSame('NULL', $row[3], 'notes are nulled');

        $plaintext = $this->compose(['exec', '-T', 'db2', 'mariadb', '-udb', '-pdb', 'db', '-N', '-e', "SELECT COUNT(*) FROM account WHERE email = 'alice@example.com'"])->getOutput();
        self::assertSame(0, (int) trim($plaintext), 'no plaintext address survives');
    }

    #[Test]
    public function noAnonymizeImportsTheOriginDataUnmasked(): void
    {
        $result = $this->runSyncTool('www2', 'anonymize.yaml', ['--no-anonymize', '--output=ci']);
        $log = $result->getOutput().$result->getErrorOutput();
        self::assertTrue($result->isSuccessful(), $log);
        self::assertStringContainsString('WARNING: Anonymization skipped', $log);
        self::assertStringNotContainsString('Anonymizing data', $log);

        $plaintext = $this->compose(['exec', '-T', 'db2', 'mariadb', '-udb', '-pdb', 'db', '-N', '-e', "SELECT COUNT(*) FROM account WHERE email = 'alice@example.com'"])->getOutput();
        self::assertSame(1, (int) trim($plaintext), 'the origin address arrives unmasked');
    }

    /** The preset blanks TYPO3's NOT NULL text columns with '' instead of NULL, which strict SQL mode rejects. */
    #[Test]
    public function theTypo3PresetMasksTheCoreUserTablesDespiteTheirNotNullColumns(): void
    {
        $varchars = static fn (array $columns): string => implode(', ', array_map(static fn (string $column): string => $column." VARCHAR(255) DEFAULT '' NOT NULL", $columns));
        $totp = '{"totp":"secret"}';
        $this->mysql('db1', 'DROP TABLE IF EXISTS fe_users, be_users;'
            .' CREATE TABLE fe_users (uid INT PRIMARY KEY, '.$varchars(['username', 'password', 'name', 'first_name', 'middle_name', 'last_name', 'address', 'telephone', 'fax', 'email', 'title', 'zip', 'city', 'country', 'www', 'company', 'description']).', mfa MEDIUMBLOB);'
            .' CREATE TABLE be_users (uid INT PRIMARY KEY, '.$varchars(['username', 'password', 'email', 'realName', 'description', 'password_reset_token']).', mfa MEDIUMBLOB);'
            ." INSERT INTO fe_users VALUES (1, 'alice', 'pwhash', 'Alice Example', 'Alice', 'M', 'Example', 'Main St 1', '555', '556', 'alice@example.com', 'Dr', '12345', 'Berlin', 'DE', 'example.com', 'ACME', 'note', '{$totp}');"
            ." INSERT INTO be_users VALUES (1, 'admin', 'pwhash', 'admin@example.com', 'Ada Admin', 'note', 'token', '{$totp}');");

        try {
            $result = $this->runSyncTool('www2', 'anonymize-typo3-preset.yaml');
            self::assertTrue($result->isSuccessful(), $result->getOutput().$result->getErrorOutput());

            $fe = $this->mysqlRow('db2', 'SELECT username, password, name, first_name, middle_name, last_name, address, telephone, fax, title, zip, city, country, www, company, description, ISNULL(mfa) FROM fe_users');
            self::assertSame(['alice', 'pwhash', 'Redacted', 'Redacted', '', 'Redacted', '', '', '', '', '', '', '', '', '', '', '1'], $fe, 'logins stay, personal columns are blanked, the TOTP secret is gone');

            $feMail = $this->mysqlRow('db2', 'SELECT email FROM fe_users');
            self::assertMatchesRegularExpression('#^[0-9a-f]{32}@example\.invalid$#', $feMail[0]);

            $be = $this->mysqlRow('db2', 'SELECT username, password, realName, description, password_reset_token, ISNULL(mfa) FROM be_users');
            self::assertSame(['admin', 'pwhash', 'Redacted', '', '', '1'], $be);
        } finally {
            $this->mysql('db1', 'DROP TABLE IF EXISTS fe_users, be_users;');
            $this->mysql('db2', 'DROP TABLE IF EXISTS fe_users, be_users;');
        }
    }

    /**
     * The import is done when masking fails, so the target holds plaintext. The
     * error has to say so, and the plaintext dump must not stay on either endpoint.
     */
    #[Test]
    public function aFailedMaskingStepWarnsAndLeavesNoPlaintextDumpBehind(): void
    {
        foreach (['www1', 'www2'] as $node) {
            $this->compose(['exec', '-T', $node, 'sh', '-c', 'rm -f /tmp/sync-tool_*.sql.gz']);
        }

        $result = $this->runSyncTool('www2', 'anonymize-failing.yaml');
        $log = $result->getOutput().$result->getErrorOutput();

        self::assertFalse($result->isSuccessful(), 'the sync aborts');
        self::assertStringContainsString('The target now holds unmasked data', $log);

        $plaintext = $this->compose(['exec', '-T', 'db2', 'mariadb', '-udb', '-pdb', 'db', '-N', '-e', "SELECT COUNT(*) FROM account WHERE email = 'alice@example.com'"])->getOutput();
        self::assertSame(1, (int) trim($plaintext), 'the warning is true: the origin address is in the target');

        foreach (['www1', 'www2'] as $node) {
            $left = $this->compose(['exec', '-T', $node, 'sh', '-c', 'ls /tmp/sync-tool_*.sql.gz 2>/dev/null | wc -l'])->getOutput();
            self::assertSame(0, (int) trim($left), sprintf('no plaintext dump stays on %s', $node));
        }
    }

    /** A failing after_dump comes after the main import, so the target already holds the unmasked rows. */
    #[Test]
    public function aFailedAfterDumpImportWarnsThatTheTargetHoldsUnmaskedData(): void
    {
        foreach (['www1', 'www2'] as $node) {
            $this->compose(['exec', '-T', $node, 'sh', '-c', 'rm -f /tmp/sync-tool_*.sql.gz']);
        }

        $this->compose(['exec', '-T', 'www2', 'sh', '-c', 'echo "INSERT INTO no_such_table VALUES (1);" > /tmp/sync-tool-bad-after-dump.sql']);

        try {
            $result = $this->runSyncTool('www2', 'anonymize-failing-after-dump.yaml');
            $log = $result->getOutput().$result->getErrorOutput();

            self::assertFalse($result->isSuccessful(), 'the sync aborts');
            self::assertStringContainsString('now holds unmasked data', $log);

            $plaintext = $this->compose(['exec', '-T', 'db2', 'mariadb', '-udb', '-pdb', 'db', '-N', '-e', "SELECT COUNT(*) FROM account WHERE email = 'alice@example.com'"])->getOutput();
            self::assertSame(1, (int) trim($plaintext), 'the warning is true: the origin address is in the target');

            foreach (['www1', 'www2'] as $node) {
                $left = $this->compose(['exec', '-T', $node, 'sh', '-c', 'ls /tmp/sync-tool_*.sql.gz 2>/dev/null | wc -l'])->getOutput();
                self::assertSame(0, (int) trim($left), sprintf('no plaintext dump stays on %s', $node));
            }
        } finally {
            $this->compose(['exec', '-T', 'www2', 'sh', '-c', 'rm -f /tmp/sync-tool-bad-after-dump.sql /tmp/sync-tool_*.sql.gz']);
            $this->compose(['exec', '-T', 'www1', 'sh', '-c', 'rm -f /tmp/sync-tool_*.sql.gz']);
        }
    }

    /** A failing second rule must not leave the first one committed: the masking is all or nothing. */
    #[Test]
    public function aFailingMaskingRuleLeavesNoColumnHalfMasked(): void
    {
        $result = $this->runSyncTool('www2', 'anonymize-failing-late.yaml');

        self::assertFalse($result->isSuccessful(), 'the sync aborts');
        self::assertStringContainsString('The target now holds unmasked data', $result->getOutput().$result->getErrorOutput(), 'it died in the masking step');

        $masked = $this->compose(['exec', '-T', 'db2', 'mariadb', '-udb', '-pdb', 'db', '-N', '-e', "SELECT COUNT(*) FROM account WHERE email LIKE '%@example.invalid'"])->getOutput();
        $plaintext = $this->compose(['exec', '-T', 'db2', 'mariadb', '-udb', '-pdb', 'db', '-N', '-e', "SELECT COUNT(*) FROM account WHERE email = 'alice@example.com'"])->getOutput();

        self::assertSame(0, (int) trim($masked), 'the valid first rule was rolled back');
        self::assertSame(1, (int) trim($plaintext), 'the copy is entirely unmasked, not half and half');
    }

    /** A text column that looks personal and has no rule is reported on the origin, and the sync still runs. */
    #[Test]
    public function aPersonalLookingColumnWithoutARuleIsReported(): void
    {
        $this->mysql('db1', 'DROP TABLE IF EXISTS pii_probe; CREATE TABLE pii_probe (id INT, sender_mail VARCHAR(255));');

        try {
            $result = $this->runSyncTool('www2', 'anonymize.yaml', ['--output=ci']);
            $log = $result->getOutput().$result->getErrorOutput();

            self::assertTrue($result->isSuccessful(), $log);
            self::assertStringContainsString('WARNING: 1 column looks personal and has no anonymize rule', $log);
            self::assertStringContainsString('pii_probe.sender_mail', $log);
            self::assertStringNotContainsString('account.email', $log, 'a column with a rule is not reported');
        } finally {
            $this->mysql('db1', 'DROP TABLE IF EXISTS pii_probe;');
            $this->mysql('db2', 'DROP TABLE IF EXISTS pii_probe;');
        }
    }

    #[Test]
    public function aStrictCheckStopsTheSyncBeforeAnythingIsDumped(): void
    {
        $this->compose(['exec', '-T', 'www1', 'sh', '-c', 'rm -f /tmp/sync-tool_*.sql.gz']);
        $this->mysql('db1', 'DROP TABLE IF EXISTS pii_probe; CREATE TABLE pii_probe (id INT, sender_mail VARCHAR(255));');

        try {
            $result = $this->runSyncTool('www2', 'anonymize-pii-strict.yaml', ['--output=ci']);
            $log = $result->getOutput().$result->getErrorOutput();

            self::assertFalse($result->isSuccessful(), 'the sync aborts');
            self::assertStringContainsString('pii_probe.sender_mail', $log);

            $dumps = $this->compose(['exec', '-T', 'www1', 'sh', '-c', 'ls /tmp/sync-tool_*.sql.gz 2>/dev/null | wc -l'])->getOutput();
            self::assertSame(0, (int) trim($dumps), 'nothing was dumped on the origin');
        } finally {
            $this->mysql('db1', 'DROP TABLE IF EXISTS pii_probe;');
        }
    }

    #[Test]
    public function postgresReportsAPersonalLookingColumnWithoutARule(): void
    {
        $this->postgres('pgdb1', 'DROP TABLE IF EXISTS pii_probe; CREATE TABLE pii_probe (id int, sender_mail text);');

        try {
            $result = $this->runSyncTool('www2', 'postgres-pii.yaml', ['--output=ci']);
            $log = $result->getOutput().$result->getErrorOutput();

            self::assertTrue($result->isSuccessful(), $log);
            self::assertStringContainsString('pii_probe.sender_mail', $log);
            self::assertStringNotContainsString('person.name', $log, 'a column with a rule is not reported');
        } finally {
            $this->postgres('pgdb1', 'DROP TABLE IF EXISTS pii_probe');
            $this->postgres('pgdb2', 'DROP TABLE IF EXISTS pii_probe');
        }
    }

    /**
     * The config's origin is the remote www1, which the command must never need:
     * only the local db2 is masked in place, with no dump, transfer or import.
     */
    #[Test]
    public function remoteStderrStaysOutOfTheCommandOutput(): void
    {
        $code = <<<'PHP'
            require '/app/vendor/autoload.php';
            $client = KonradMichalik\SyncTool\Config\ClientConfig::fromArray(['host' => 'www1', 'user' => 'root', 'password' => 'root', 'port' => 22]);
            $ssh = (new KonradMichalik\SyncTool\Remote\SshClientFactory())->create($client, hostKeyChecking: KonradMichalik\SyncTool\Enum\HostKeyCheckingMode::Off);
            echo (new KonradMichalik\SyncTool\Remote\SshCommandRunner($ssh))->run('echo "warning: setlocale" >&2; echo OK');
            PHP;

        $result = $this->compose(['exec', '-T', 'www2', 'php', '-r', $code]);

        self::assertTrue($result->isSuccessful(), $result->getOutput().$result->getErrorOutput());
        self::assertSame('OK', $result->getOutput());
    }

    #[Test]
    public function anonymizeMasksAnExistingTargetDatabaseInPlace(): void
    {
        $this->mysql('db2', "DELETE FROM account; INSERT INTO account (email, password, display_name, notes) VALUES ('carol@example.com', 'secret', 'Carol', 'note');");

        $result = $this->compose([
            'exec', '-T', 'www2',
            'php', '/app/bin/sync-tool', 'anonymize', '-f', '/app/docker/configs/anonymize.yaml', '-y', '-v',
        ]);
        $log = $result->getOutput().$result->getErrorOutput();
        self::assertTrue($result->isSuccessful(), $log);
        self::assertStringContainsString('Anonymizing data', $log);
        self::assertStringNotContainsString('Importing dump', $log);

        $row = $this->mysqlRow('db2', 'SELECT email, display_name, notes FROM account LIMIT 1');

        self::assertMatchesRegularExpression('#^[0-9a-f]{32}@example\\.invalid$#', $row[0], 'email is hashed into the reserved domain');
        self::assertSame('Redacted', $row[1]);
        self::assertSame('NULL', $row[2]);
        self::assertSame(1, $this->rowCountOf('db2', 'account'), 'nothing was imported on top');
    }

    /**
     * Auto-detected credentials rebuild the endpoint objects mid-run. That used to
     * drop the target's anonymize rules, so masking was skipped without a warning
     * in exactly the configuration style the documentation recommends. Every unit
     * test passed, because no scenario crossed auto-detection with a target-side
     * feature.
     */
    #[Test]
    public function anonymizationSurvivesCredentialAutoDetectionOnBothEndpoints(): void
    {
        $result = $this->runSyncTool('www2', 'autodetect-anonymize.yaml');
        self::assertTrue($result->isSuccessful(), $result->getOutput().$result->getErrorOutput());

        self::assertStringContainsString(
            'Anonymizing data',
            $result->getOutput().$result->getErrorOutput(),
            'the masking step has to run, not just be counted',
        );

        $plaintext = $this->compose([
            'exec', '-T', 'db2', 'mariadb', '-udb', '-pdb', 'db', '-N', '-e',
            "SELECT COUNT(*) FROM account WHERE email IN ('alice@example.com', 'bob@example.com')",
        ])->getOutput();
        self::assertSame(0, (int) trim($plaintext), 'no plaintext address reaches the target');

        $row = $this->mysqlRow('db2', "SELECT email, display_name FROM account WHERE email LIKE '%@example.invalid' LIMIT 1");
        self::assertMatchesRegularExpression('#^[0-9a-f]{32}@example\\.invalid$#', $row[0]);
        self::assertSame('Redacted', $row[1]);
    }

    private function resetDatabases(): void
    {
        $this->mysql('db1', 'DROP TABLE IF EXISTS person, cache_a, cache_b; CREATE TABLE person (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(255)); INSERT INTO person (name) VALUES ("Alice"),("Bob"),("Carol");');
        // cache_* and keep_me are left behind by the truncate scenario, and the
        // ignore-wildcard scenario asserts they are absent from the target.
        $this->mysql('db2', 'DROP TABLE IF EXISTS legacy, cache_a, cache_b, keep_me; DROP TABLE IF EXISTS person; CREATE TABLE person (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(255));');
    }

    private function rowCount(string $dbService): int
    {
        return $this->rowCountOf($dbService, 'person');
    }

    private function rowCountOf(string $dbService, string $table): int
    {
        $output = $this->compose(['exec', '-T', $dbService, 'mariadb', '-udb', '-pdb', 'db', '-N', '-e', sprintf('SELECT COUNT(*) FROM %s;', $table)])->getOutput();

        return (int) trim($output);
    }

    private function mysql(string $dbService, string $sql): void
    {
        $this->compose(['exec', '-T', $dbService, 'mariadb', '-udb', '-pdb', 'db', '-e', $sql]);
    }

    /**
     * @return list<string>
     */
    private function mysqlRow(string $dbService, string $sql): array
    {
        $output = $this->compose(['exec', '-T', $dbService, 'mariadb', '-udb', '-pdb', 'db', '-N', '-e', $sql])->getOutput();

        return array_map(trim(...), explode("\t", trim($output)));
    }

    /**
     * @param list<string> $options
     */
    private function postgres(string $dbService, string $sql, array $options = []): string
    {
        return $this->compose(['exec', '-T', $dbService, 'psql', '-U', 'db', '-d', 'db', '-v', 'ON_ERROR_STOP=1', ...$options, '-c', $sql])->getOutput();
    }

    private function postgresRowCount(string $dbService, string $table): int
    {
        return (int) trim($this->postgres($dbService, sprintf('SELECT COUNT(*) FROM %s;', $table), ['-t', '-A']));
    }

    private function tableCount(string $dbService, string $table): int
    {
        $output = $this->compose(['exec', '-T', $dbService, 'mariadb', '-udb', '-pdb', 'db', '-N', '-e', sprintf("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='db' AND table_name='%s';", $table)])->getOutput();

        return (int) trim($output);
    }

    /**
     * @param list<string> $extraArgs
     */
    private function runSyncTool(string $node, string $configFile, array $extraArgs = []): Process
    {
        return $this->compose([
            'exec', '-T', $node,
            'php', '/app/bin/sync-tool', '-f', '/app/docker/configs/'.$configFile, '-y',
            ...$extraArgs,
        ]);
    }

    private function isStackRunning(): bool
    {
        $process = $this->compose(['ps', '--status', 'running', '--services']);

        return $process->isSuccessful() && str_contains($process->getOutput(), 'www2');
    }

    /**
     * @param list<string> $arguments
     */
    private function compose(array $arguments): Process
    {
        $process = new Process(['docker', 'compose', ...$arguments], self::COMPOSE_DIR);
        $process->setTimeout(120.0);
        $process->run();

        return $process;
    }
}
