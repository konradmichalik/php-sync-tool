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

namespace KonradMichalik\SyncTool\Tests\Unit\Command;

use KonradMichalik\SyncTool\Application;
use KonradMichalik\SyncTool\Command\{AnonymizeCommand, SyncCommand};
use KonradMichalik\SyncTool\Config\{ConfigLoader, ConfigResolver};
use KonradMichalik\SyncTool\Tests\Fixture\{FakePackageVersionSource, PipedCli};
use KonradMichalik\SyncTool\Update\UpdateChecker;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Throwable;

use function dirname;

/**
 * SyncCommandTest.
 *
 * @author Konrad Michalik <km@move-elevator.de>
 * @license GPL-3.0-or-later
 */
final class SyncCommandTest extends TestCase
{
    private const string LEGACY_STAGING = "origin:\n  host: o.example.com\n  user: deploy\n  db: {name: a, user: r, password: r}\ntarget:\n  db: {name: b, user: r, password: r}\n  anonymize: {account: {email: email}}\n";
    private string $dir;

    protected function setUp(): void
    {
        $dir = sys_get_temp_dir().'/db-sync-cmd-'.uniqid();
        mkdir($dir);
        $this->dir = $dir;
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->dir.'/*') ?: []);
        rmdir($this->dir);
    }

    #[Test]
    public function dryRunResolvesConfigAndReportsMode(): void
    {
        $file = $this->dir.'/sync.yaml';
        file_put_contents($file, <<<'YAML'
            origin:
              host: origin.example.com
              user: deploy
              db:
                name: app
                user: app
                password: secret
            target:
              path: /var/www
              db:
                name: app_local
                user: root
                password: root
            YAML);

        $tester = $this->tester();
        $exitCode = $tester->execute(['--config-file' => $file, '--dry-run' => true], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]);

        self::assertSame(0, $exitCode);
        $output = $tester->getDisplay();
        self::assertStringContainsString('RECEIVER', $output);
        self::assertStringContainsString('Dry run', $output);
    }

    #[Test]
    public function invalidConfigReportsValidationError(): void
    {
        $file = $this->dir.'/bad.yaml';
        file_put_contents($file, "type: Joomla\n");

        $tester = $this->tester();
        $exitCode = $tester->execute(['--config-file' => $file, '--dry-run' => true]);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('validation failed', $tester->getDisplay());
    }

    #[Test]
    public function noAnonymizeWarnsThatMaskingIsSkipped(): void
    {
        $file = $this->dir.'/noanon.yaml';
        file_put_contents($file, self::LEGACY_STAGING);

        $tester = $this->tester();
        $tester->execute(['--config-file' => $file, '--no-anonymize' => true, '--dry-run' => true]);

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('Anonymization skipped', $tester->getDisplay());
    }

    #[Test]
    public function noAnonymizeWarnsInCiOutputToo(): void
    {
        $file = $this->dir.'/noanon-ci.yaml';
        file_put_contents($file, self::LEGACY_STAGING);

        $tester = $this->tester();
        $tester->execute(['--config-file' => $file, '--no-anonymize' => true, '--dry-run' => true, '--output' => 'ci']);

        self::assertStringContainsString('WARNING: Anonymization skipped', $tester->getDisplay());
    }

    #[Test]
    public function noAnonymizeDropsTheRulesBeforeValidation(): void
    {
        $file = $this->dir.'/badrule.yaml';
        file_put_contents($file, str_replace('{account: {email: email}}', '{account: {email: bogus}}', self::LEGACY_STAGING));

        $without = $this->tester();
        $without->execute(['--config-file' => $file, '--dry-run' => true]);
        self::assertSame(1, $without->getStatusCode());

        $with = $this->tester();
        $with->execute(['--config-file' => $file, '--no-anonymize' => true, '--dry-run' => true]);
        self::assertSame(0, $with->getStatusCode(), $with->getDisplay());
    }

    #[Test]
    public function noAnonymizeStaysSilentWithoutRules(): void
    {
        $file = $this->dir.'/norules.yaml';
        file_put_contents($file, "origin:\n  host: o.example.com\n  user: deploy\n  db: {name: a, user: r, password: r}\ntarget:\n  db: {name: b, user: r, password: r}\n");

        $tester = $this->tester();
        $tester->execute(['--config-file' => $file, '--no-anonymize' => true, '--dry-run' => true]);

        self::assertStringNotContainsString('Anonymization skipped', $tester->getDisplay());
    }

    #[Test]
    public function withoutTheFlagNoWarningAppears(): void
    {
        $file = $this->dir.'/anon.yaml';
        file_put_contents($file, self::LEGACY_STAGING);

        $tester = $this->tester();
        $tester->execute(['--config-file' => $file, '--dry-run' => true]);

        self::assertStringNotContainsString('Anonymization skipped', $tester->getDisplay());
    }

    #[Test]
    public function reverseSwapsOriginAndTarget(): void
    {
        $file = $this->dir.'/rev.yaml';
        file_put_contents($file, <<<'YAML'
            origin:
              path: /var/www
              db: {name: local, user: root, password: root}
            target:
              host: prod.example.com
              user: deploy
              db: {name: prod, user: prod, password: prod}
            YAML);

        $tester = $this->tester();
        $tester->execute(['--config-file' => $file, '--reverse' => true, '--dry-run' => true], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]);

        // Without reverse this is SENDER (local→remote); after the swap the
        // remote prod becomes the origin → RECEIVER (remote→local).
        self::assertStringContainsString('RECEIVER', $tester->getDisplay());
    }

    #[Test]
    public function originHostAndDbOptionsOverrideConfig(): void
    {
        $file = $this->dir.'/ovr.yaml';
        file_put_contents($file, <<<'YAML'
            origin:
              path: /var/www
              db: {name: a, user: root, password: root}
            target:
              path: /var/www
              db: {name: b, user: root, password: root}
            YAML);

        $tester = $this->tester();
        $exitCode = $tester->execute([
            '--config-file' => $file,
            '--origin-host' => 'remote.example.com',
            '--origin-db-name' => 'remotedb',
            '--dry-run' => true,
        ], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]);

        self::assertSame(0, $exitCode);
        $output = $tester->getDisplay();
        // origin gained a host via CLI → it is now remote → RECEIVER, target stays local.
        self::assertStringContainsString('remote (remote.example.com)', $output);
        self::assertStringContainsString('RECEIVER', $output);
    }

    #[Test]
    public function logFileAndJsonLogOptionsAreAccepted(): void
    {
        $file = $this->dir.'/log.yaml';
        file_put_contents($file, <<<'YAML'
            origin:
              host: origin.example.com
              user: deploy
              db: {name: app, user: app, password: secret}
            target:
              path: /var/www
              db: {name: local, user: root, password: root}
            YAML);

        $tester = $this->tester();
        $exitCode = $tester->execute([
            '--config-file' => $file,
            '--json-log' => true,
            '--log-file' => $this->dir.'/run.log',
            '--dry-run' => true,
        ], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]);

        self::assertSame(0, $exitCode);
        self::assertStringContainsString('RECEIVER', $tester->getDisplay());
    }

    #[Test]
    public function ciOutputModeEmitsPlainSummary(): void
    {
        $file = $this->dir.'/ci.yaml';
        file_put_contents($file, "origin: {host: o.example.com, user: u, db: {name: a, user: a, password: a}}\ntarget: {path: /var/www, db: {name: b, user: r, password: r}}\n");

        $tester = $this->tester();
        $tester->execute(['--config-file' => $file, '--output' => 'ci', '--dry-run' => true]);

        $out = $tester->getDisplay();
        self::assertStringContainsString('RECEIVER', $out);
        self::assertStringNotContainsString('[OK]', $out); // no SymfonyStyle box in ci mode
    }

    #[Test]
    public function unknownOutputModeFails(): void
    {
        $file = $this->dir.'/bad-out.yaml';
        file_put_contents($file, "origin: {path: /a, db: {name: a, user: a, password: a}}\ntarget: {path: /b, db: {name: b, user: r, password: r}}\n");

        $tester = $this->tester();
        $exit = $tester->execute(['--config-file' => $file, '--output' => 'nope', '--dry-run' => true]);
        self::assertSame(1, $exit);
    }

    #[Test]
    public function quietModeStillShowsErrorsAtQuietVerbosity(): void
    {
        $file = $this->dir.'/q.yaml';
        file_put_contents($file, "type: Joomla\n");

        $tester = $this->tester();
        $exit = $tester->execute(
            ['--config-file' => $file, '--output' => 'quiet', '--dry-run' => true],
            ['verbosity' => OutputInterface::VERBOSITY_QUIET],
        );

        self::assertSame(1, $exit);
        self::assertStringContainsString('validation failed', $tester->getDisplay());
    }

    #[Test]
    public function importFileWithoutOriginValidatesAndResolves(): void
    {
        $file = $this->dir.'/imp.yaml';
        file_put_contents($file, "target:\n  db: {name: db, user: r, password: r}\n");

        $tester = $this->tester();
        $exit = $tester->execute([
            '--config-file' => $file,
            '--import-file' => '/tmp/seed.sql',
            '--dry-run' => true,
        ]);

        self::assertSame(0, $exit, $tester->getDisplay());
    }

    #[Test]
    public function hostLinkResolvesEndpointFromHostFile(): void
    {
        $hosts = $this->dir.'/hosts.yaml';
        file_put_contents($hosts, "prod:\n  host: prod.example.com\n  user: deploy\n  db: {name: p, user: p, password: p}\n");
        $config = $this->dir.'/linked.yaml';
        file_put_contents($config, "origin:\n  link: \"@prod\"\ntarget:\n  path: /var/www\n  db: {name: l, user: r, password: r}\n");

        $tester = $this->tester();
        $exit = $tester->execute([
            '--config-file' => $config,
            '--host-file' => $hosts,
            '--dry-run' => true,
        ], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]);

        self::assertSame(0, $exit, $tester->getDisplay());
        self::assertStringContainsString('remote (prod.example.com)', $tester->getDisplay());
    }

    #[Test]
    public function resolvesEndpointsFromHostFileArguments(): void
    {
        $hosts = $this->dir.'/pool.yaml';
        file_put_contents($hosts, <<<'YAML'
            prod:
              host: prod.example.com
              user: deploy
              db: {name: p, user: p, password: p}
            staging:
              host: staging.example.com
              user: deploy
              db: {name: s, user: s, password: s}
            YAML);

        $tester = $this->tester();
        $exit = $tester->execute([
            'origin' => 'prod',
            'target' => 'staging',
            '--host-file' => $hosts,
            '--dry-run' => true,
        ], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]);

        self::assertSame(0, $exit, $tester->getDisplay());
        self::assertStringContainsString('prod.example.com', $tester->getDisplay());
        self::assertStringContainsString('staging.example.com', $tester->getDisplay());
    }

    #[Test]
    public function muteVerboseTransferAndAfterDumpFlagsAreApplied(): void
    {
        $file = $this->dir.'/flags.yaml';
        file_put_contents($file, <<<'YAML'
            origin:
              path: /var/www
              db: {name: a, user: root, password: root}
            target:
              path: /var/www2
              db: {name: b, user: root, password: root}
            YAML);

        $tester = $this->tester();
        $exit = $tester->execute(
            [
                '--config-file' => $file,
                '--mute' => true,
                '--no-rsync' => true,
                '--target-after-dump' => '/seed/extra.sql.gz',
                '--dry-run' => true,
            ],
            ['verbosity' => OutputInterface::VERBOSITY_VERBOSE],
        );

        self::assertSame(0, $exit, $tester->getDisplay());
    }

    /**
     * db-sync-tool made rsync opt-in via `--use-rsync`. rsync is now the
     * default, so the flag is a no-op, but callers built against the old CLI
     * (e.g. move-elevator/deployer-tools) must not fail outright.
     */
    #[Test]
    public function useRsyncFlagFromDbSyncToolIsAcceptedAsNoOp(): void
    {
        $file = $this->dir.'/use-rsync.yaml';
        file_put_contents($file, <<<'YAML'
            origin:
              path: /var/www
              db: {name: a, user: root, password: root}
            target:
              path: /var/www2
              db: {name: b, user: root, password: root}
            YAML);

        $tester = $this->tester();
        $exit = $tester->execute([
            '--config-file' => $file,
            '--mute' => true,
            '--use-rsync' => true,
            '--dry-run' => true,
        ]);

        self::assertSame(0, $exit, $tester->getDisplay());
    }

    /**
     * `check_for_updates` is opt-in: no notice, and no reason to have made
     * the (fake, here) network call at all, unless the flag is set.
     */
    #[Test]
    public function checkForUpdatesReportsANewerReleaseWhenEnabled(): void
    {
        $file = $this->dir.'/updates.yaml';
        file_put_contents($file, <<<'YAML'
            origin:
              path: /var/www
              db: {name: a, user: root, password: root}
            target:
              path: /var/www2
              db: {name: b, user: root, password: root}
            YAML);

        $checker = new UpdateChecker(new FakePackageVersionSource(['9.9.9']));
        $tester = new CommandTester(new SyncCommand(updateChecker: $checker));
        $exit = $tester->execute([
            '--config-file' => $file,
            '--check-for-updates' => true,
            '--dry-run' => true,
        ]);

        self::assertSame(0, $exit, $tester->getDisplay());
        self::assertStringContainsString('9.9.9', $tester->getDisplay());
    }

    /**
     * CI/JSON/Quiet consumers parse a fixed line format, or asked for
     * silence outright; an update notice has no place in either.
     */
    #[Test]
    public function checkForUpdatesStaysSilentInNonInteractiveOutputModes(): void
    {
        $file = $this->dir.'/no-updates-ci.yaml';
        file_put_contents($file, <<<'YAML'
            origin:
              path: /var/www
              db: {name: a, user: root, password: root}
            target:
              path: /var/www2
              db: {name: b, user: root, password: root}
            YAML);

        $checker = new UpdateChecker(new FakePackageVersionSource(['9.9.9']));
        $tester = new CommandTester(new SyncCommand(updateChecker: $checker));
        $exit = $tester->execute([
            '--config-file' => $file,
            '--check-for-updates' => true,
            '--output' => 'ci',
            '--dry-run' => true,
        ]);

        self::assertSame(0, $exit, $tester->getDisplay());
        self::assertStringNotContainsString('9.9.9', $tester->getDisplay());
    }

    #[Test]
    public function checkForUpdatesStaysSilentWhenNotEnabled(): void
    {
        $file = $this->dir.'/no-updates.yaml';
        file_put_contents($file, <<<'YAML'
            origin:
              path: /var/www
              db: {name: a, user: root, password: root}
            target:
              path: /var/www2
              db: {name: b, user: root, password: root}
            YAML);

        $checker = new UpdateChecker(new FakePackageVersionSource(['9.9.9']));
        $tester = new CommandTester(new SyncCommand(updateChecker: $checker));
        $exit = $tester->execute([
            '--config-file' => $file,
            '--dry-run' => true,
        ]);

        self::assertSame(0, $exit, $tester->getDisplay());
        self::assertStringNotContainsString('9.9.9', $tester->getDisplay());
    }

    /**
     * The deployer configurations in the field use the legacy `files.config`
     * shape, so the override has to land in both.
     */
    #[Test]
    public function theFilesTargetReachesBothDocumentedShapes(): void
    {
        $command = new class extends SyncCommand {
            /**
             * @param array<string, mixed> $config
             *
             * @return array<string, mixed>
             */
            public function apply(array $config, string $target): array
            {
                return $this->applyFilesTarget($config, $target);
            }
        };

        $flat = $command->apply(['files' => [['origin' => '/a']]], '/new');
        self::assertSame([['origin' => '/a', 'target' => '/new']], $flat['files']);

        $nested = $command->apply(
            ['files' => ['config' => [['origin' => '/a']], 'option' => ['--delete']]],
            '/new',
        );
        self::assertSame([['origin' => '/a', 'target' => '/new']], $nested['files']['config']);
        self::assertSame(['--delete'], $nested['files']['option'], 'the option list survives');
    }

    /**
     * The override steers a configured entry. With nothing to steer it would
     * silently sync nothing, so it says so instead.
     */
    #[Test]
    public function filesTargetWithoutAnyFileEntryIsReported(): void
    {
        $file = $this->dir.'/nofiles.yaml';
        file_put_contents($file, <<<'YAML'
            origin:
              path: /var/www
              db: {name: a, user: root, password: root}
            target:
              path: /var/www2
              db: {name: b, user: root, password: root}
            YAML);

        $tester = $this->tester();
        $exit = $tester->execute([
            '--config-file' => $file,
            '--files-target' => '/var/www2/fileadmin',
            '--files-only' => true,
            '--dry-run' => true,
        ]);

        self::assertSame(1, $exit);
        self::assertStringContainsString('files', $tester->getDisplay());
    }

    #[Test]
    public function decliningTheConfirmationAbortsBeforeAnyWrite(): void
    {
        $file = $this->dir.'/confirm.yaml';
        file_put_contents($file, "target:\n  db: {name: db, user: r, password: r}\n");

        $tester = $this->tester();
        $tester->setInputs(['no']);
        // ImportLocal is a protectable, purely local mode (no SSH) → the prompt fires
        // and a "no" answer must abort before checkDump/import ever runs.
        $exit = $tester->execute(
            ['--config-file' => $file, '--import-file' => '/tmp/seed.sql'],
            ['interactive' => true],
        );

        self::assertSame(0, $exit, $tester->getDisplay());
        $output = $tester->getDisplay();
        self::assertStringContainsString('This overwrites', $output);
        self::assertStringContainsString('Aborted by user', $output);
    }

    /**
     * A files-only run never touches a database, so the prompt must not claim it does.
     */
    #[Test]
    public function filesOnlyConfirmationNamesFilesNotTheDatabase(): void
    {
        $output = $this->declinedPromptFor(['--files-only' => true]);

        self::assertStringContainsString('This overwrites files on the local system. Continue?', $output);
    }

    /**
     * keep_dump skips the import, so a run with files only writes files.
     */
    #[Test]
    public function keepDumpWithFilesConfirmationNamesOnlyFiles(): void
    {
        $output = $this->declinedPromptFor(['--with-files' => true, '--keep-dump' => true]);

        self::assertStringContainsString('This overwrites files on the local system. Continue?', $output);
    }

    /**
     * One host, one database is a dump for the database, but the file sync still
     * overwrites the target, so the run has to ask.
     */
    #[Test]
    public function aSameHostDumpThatSyncsFilesAsksFirst(): void
    {
        $file = $this->dir.'/same-host-files.yaml';
        file_put_contents($file, <<<'YAML'
            origin:
              path: /var/www
              db: {name: a, user: root, password: root}
            target:
              path: /var/www
              db: {name: a, user: root, password: root}
            files:
              - {origin: /var/www/fileadmin, target: /var/www/fileadmin_copy}
            YAML);

        $tester = $this->tester();
        $tester->setInputs(['no']);
        $tester->execute(['--config-file' => $file, '--files-only' => true], ['interactive' => true]);

        self::assertStringContainsString('This overwrites files on the local system. Continue?', $tester->getDisplay());
        self::assertStringContainsString('Aborted by user', $tester->getDisplay());
    }

    #[Test]
    public function withFilesConfirmationNamesDatabaseAndFiles(): void
    {
        $output = $this->declinedPromptFor(['--with-files' => true]);

        self::assertStringContainsString('This overwrites the local database and files. Continue?', $output);
    }

    /**
     * `--with-files` is valid without a `files` list, and then only the database is written.
     */
    #[Test]
    public function withFilesButNoFileEntriesNamesOnlyTheDatabase(): void
    {
        $file = $this->dir.'/with-files-no-entries.yaml';
        file_put_contents($file, "target:\n  db: {name: db, user: r, password: r}\n");

        $tester = $this->tester();
        $tester->setInputs(['no']);
        $tester->execute(
            ['--config-file' => $file, '--import-file' => '/tmp/seed.sql', '--with-files' => true],
            ['interactive' => true],
        );

        self::assertStringContainsString('This overwrites the local database. Continue?', $tester->getDisplay());
    }

    #[Test]
    public function yesFlagSkipsTheConfirmationPrompt(): void
    {
        $file = $this->dir.'/confirm-yes.yaml';
        file_put_contents($file, "target:\n  db: {name: db, user: r, password: r}\n");

        $tester = $this->tester();
        $tester->setInputs(['no']); // queued but must never be consumed
        $exit = $tester->execute(
            ['--config-file' => $file, '--import-file' => '/tmp/does-not-exist.sql', '--yes' => true],
            ['interactive' => true],
        );

        $output = $tester->getDisplay();
        // No prompt, no abort — it proceeds straight into the sync and fails on the
        // missing local dump file (checkDump), proving the confirmation was skipped.
        self::assertSame(1, $exit, $output);
        self::assertStringNotContainsString('This overwrites', $output);
        self::assertStringNotContainsString('Aborted by user', $output);
    }

    /**
     * A deploy has nobody to answer a prompt, so the run has to fail with a
     * sentence naming the endpoint rather than block on a hidden question.
     *
     * Driven through `--force-password`, which needs a password by definition:
     * without it the outcome would depend on whether the machine running the
     * suite happens to have a loaded SSH agent.
     */
    #[Test]
    public function aNonInteractiveRunIsToldWhatAuthenticationIsMissing(): void
    {
        $file = $this->dir.'/no-auth.yaml';
        file_put_contents($file, "origin:\n  host: o.example.com\n  user: deploy\n  db: {name: a, user: r, password: r}\ntarget:\n  db: {name: b, user: r, password: r}\n");

        $tester = $this->tester();
        $exit = $tester->execute(
            ['--config-file' => $file, '--force-password' => true, '--yes' => true],
            ['interactive' => false],
        );

        self::assertSame(1, $exit);
        self::assertStringContainsString('No SSH authentication configured for deploy@o.example.com', $tester->getDisplay());
    }

    /**
     * The prompt is the point of the flag. Without it, --force-password could only
     * work when a password was already configured.
     */
    #[Test]
    public function forcePasswordAsksForAPasswordOnATerminal(): void
    {
        $file = $this->dir.'/force-password.yaml';
        file_put_contents($file, "origin:\n  host: o.example.com\n  user: deploy\n  ssh_key: /dev/null\n  db: {name: a, user: r, password: r}\ntarget:\n  db: {name: b, user: r, password: r}\n");

        $tester = $this->tester();
        $tester->setInputs(['s3cret']);

        try {
            $tester->execute(
                ['--config-file' => $file, '--force-password' => true, '--yes' => true],
                ['interactive' => true],
            );
        } catch (Throwable) {
            // The answer is accepted and the run goes on to connect, which this host
            // cannot do. The prompt having happened is what is under test.
        }

        self::assertStringContainsString('SSH password for deploy@o.example.com', $tester->getDisplay());
    }

    /**
     * Guards against the endless prompt on a stdin that only yields empty answers.
     */
    #[Test]
    public function emptyPasswordAnswersGiveUpAfterThreeAttempts(): void
    {
        $file = $this->dir.'/empty-password.yaml';
        file_put_contents($file, "origin:\n  host: o.example.com\n  user: deploy\n  ssh_key: /dev/null\n  db: {name: a, user: r, password: r}\ntarget:\n  db: {name: b, user: r, password: r}\n");

        $tester = $this->tester();
        $tester->setInputs(['', '', '']);
        $exit = $tester->execute(
            ['--config-file' => $file, '--force-password' => true, '--yes' => true],
            ['interactive' => true],
        );

        self::assertSame(1, $exit);
        self::assertStringContainsString('No SSH password given for deploy@o.example.com', $tester->getDisplay());
    }

    /**
     * Symfony aborts a question on a closed stdin with its own exception, which
     * the command would otherwise print raw instead of naming the way out.
     */
    #[Test]
    public function aClosedStdinEndsThePasswordPromptWithAConfigError(): void
    {
        $file = $this->dir.'/closed-stdin.yaml';
        file_put_contents($file, "origin:\n  host: o.example.com\n  user: deploy\n  ssh_key: /dev/null\n  db: {name: a, user: r, password: r}\ntarget:\n  db: {name: b, user: r, password: r}\n");

        $tester = $this->tester();
        $tester->setInputs([]);
        $exit = $tester->execute(
            ['--config-file' => $file, '--force-password' => true, '--yes' => true],
            ['interactive' => true],
        );

        self::assertSame(1, $exit);
        self::assertStringContainsString('No SSH password given for deploy@o.example.com', $tester->getDisplay());
        self::assertStringContainsString('Set ssh_key, password or ssh_agent', $tester->getDisplay());
    }

    /**
     * Spaces are part of a password. Trimming them sends a different one, and
     * an all-space password used to count as no answer at all.
     */
    #[Test]
    public function aPasswordOfSpacesIsAccepted(): void
    {
        $file = $this->dir.'/space-password.yaml';
        file_put_contents($file, "origin:\n  host: o.example.com\n  user: deploy\n  ssh_key: /dev/null\n  db: {name: a, user: r, password: r}\ntarget:\n  db: {name: b, user: r, password: r}\n");

        $tester = $this->tester();
        $tester->setInputs(['   ']);

        try {
            $tester->execute(
                ['--config-file' => $file, '--force-password' => true, '--yes' => true],
                ['interactive' => true],
            );
        } catch (Throwable) {
            // The answer is accepted and the run goes on to connect, which this host
            // cannot do.
        }

        self::assertStringContainsString('SSH password for deploy@o.example.com', $tester->getDisplay());
        self::assertStringNotContainsString('The password cannot be empty', $tester->getDisplay());
        self::assertStringNotContainsString('No SSH password given', $tester->getDisplay());
    }

    /**
     * Symfony keeps a run interactive on a piped stdin (CI, Deployer,
     * `docker compose exec -T`), where nobody can answer a prompt.
     */
    #[Test]
    public function aStdinWithoutATerminalIsNotAskedForAPassword(): void
    {
        $file = $this->dir.'/piped-stdin.yaml';
        file_put_contents($file, "origin:\n  host: o.example.com\n  user: deploy\n  db: {name: a, user: r, password: r}\ntarget:\n  db: {name: b, user: r, password: r}\n");

        $process = PipedCli::run(['--config-file='.$file, '--force-password', '--yes']);

        self::assertSame(1, $process->getExitCode());
        self::assertStringContainsString('No SSH authentication configured for deploy@o.example.com', $process->getOutput().$process->getErrorOutput());
    }

    /**
     * The prompt read EOF, took "no" and exited 0, so a pipeline saw a sync that
     * never happened as a success.
     */
    #[Test]
    public function aWritingRunWithoutATerminalStopsInsteadOfReportingSuccess(): void
    {
        $file = $this->dir.'/no-terminal-confirm.yaml';
        file_put_contents($file, "origin:\n  host: o.example.com\n  user: deploy\n  password: x\n  db: {name: a, user: r, password: r}\ntarget:\n  db: {name: b, user: r, password: r}\n");

        $process = PipedCli::run(['--config-file='.$file]);
        $output = $process->getOutput().$process->getErrorOutput();

        self::assertSame(1, $process->getExitCode(), $output);
        self::assertStringContainsString('Pass --yes', $output);
        self::assertStringNotContainsString('Aborted by user', $output);
    }

    /**
     * A plain step only shows with -v, so a run reading the legacy config
     * directory never told anyone to rename it.
     */
    #[Test]
    public function aDeprecationIsShownWithoutVerbosity(): void
    {
        $display = $this->runInProject(new SyncCommand($this->projectResolver()), ['.db-sync-tool/staging.yaml' => self::LEGACY_STAGING], ['origin' => 'staging', '--dry-run' => true]);

        self::assertStringContainsString('[warning]', $display);
        self::assertStringContainsString('Rename it to .sync-tool', $display);
    }

    /**
     * An ignored legacy directory is why its configs are not found, so the
     * notice has to come with the error, not only with a run that succeeds.
     */
    #[Test]
    public function anIgnoredLegacyDirectoryIsNamedWhenTheConfigIsNotFound(): void
    {
        $display = $this->runInProject(new SyncCommand($this->projectResolver()), ['.sync-tool/other.yaml' => self::LEGACY_STAGING, '.db-sync-tool/staging.yaml' => self::LEGACY_STAGING], ['origin' => 'staging', '--dry-run' => true]);

        self::assertStringContainsString('is ignored because', $display);
    }

    #[Test]
    public function anonymizeShowsTheDeprecationToo(): void
    {
        $display = $this->runInProject(new AnonymizeCommand($this->projectResolver()), ['.db-sync-tool/staging.yaml' => self::LEGACY_STAGING], ['origin' => 'staging', '--dry-run' => true]);

        self::assertStringContainsString('Rename it to .sync-tool', $display);
    }

    #[Test]
    public function aDryRunIsNeverAskedForAPassword(): void
    {
        $file = $this->dir.'/dry-run-auth.yaml';
        file_put_contents($file, "origin:\n  host: o.example.com\n  user: deploy\n  db: {name: a, user: r, password: r}\ntarget:\n  db: {name: b, user: r, password: r}\n");

        $tester = $this->tester();
        $exit = $tester->execute(['--config-file' => $file, '--dry-run' => true], ['interactive' => false]);

        self::assertSame(0, $exit, $tester->getDisplay());
        self::assertStringNotContainsString('No SSH authentication', $tester->getDisplay());
    }

    /**
     * @param array<string, bool> $flags
     */
    private function declinedPromptFor(array $flags): string
    {
        $file = $this->dir.'/prompt.yaml';
        file_put_contents($file, <<<'YAML'
            origin:
              path: /var/www
              db: {name: a, user: root, password: root}
            target:
              path: /var/www2
              db: {name: b, user: root, password: root}
            files:
              - {origin: /var/www/fileadmin, target: /var/www2/fileadmin}
            YAML);

        $tester = $this->tester();
        $tester->setInputs(['no']);
        $exit = $tester->execute(['--config-file' => $file, ...$flags], ['interactive' => true]);

        $output = $tester->getDisplay();
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('Aborted by user', $output);

        return $output;
    }

    private function projectResolver(): ConfigResolver
    {
        return new ConfigResolver(new ConfigLoader(), $this->dir.'/home', $this->dir.'/work');
    }

    /**
     * @param array<string, string>      $files     paths relative to the project directory
     * @param array<string, bool|string> $arguments
     */
    private function runInProject(SyncCommand $command, array $files, array $arguments): string
    {
        mkdir($this->dir.'/home');
        foreach ($files as $path => $contents) {
            $file = $this->dir.'/work/'.$path;
            if (!is_dir(dirname($file))) {
                mkdir(dirname($file), 0o777, true);
            }
            file_put_contents($file, $contents);
        }

        $command->setApplication(new Application());
        $tester = new CommandTester($command);

        try {
            $tester->execute($arguments);
        } finally {
            foreach (array_keys($files) as $path) {
                unlink($this->dir.'/work/'.$path);
                @rmdir(dirname($this->dir.'/work/'.$path));
            }
            rmdir($this->dir.'/work');
            rmdir($this->dir.'/home');
        }

        return $tester->getDisplay();
    }

    private function tester(): CommandTester
    {
        $application = new Application();
        $command = $application->find('sync');

        return new CommandTester($command);
    }
}
