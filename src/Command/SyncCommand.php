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

namespace KonradMichalik\SyncTool\Command;

use Closure;
use KonradMichalik\SyncTool\{Application, Sync};
use KonradMichalik\SyncTool\Config\{ConfigLoader, ConfigResolver, ConfigValidator, EnvironmentAssembler, SyncConfig};
use KonradMichalik\SyncTool\Enum\{LogChannel, OutputMode};
use KonradMichalik\SyncTool\Exception\{ConfigException, InterruptedException, SyncToolException};
use KonradMichalik\SyncTool\Logging\LogWriter;
use KonradMichalik\SyncTool\Mode\{SyncModeResolver, SyncPlan, SyncSteps};
use KonradMichalik\SyncTool\Output\ConsoleReporter;
use KonradMichalik\SyncTool\Output\Progress\NullSyncProgress;
use KonradMichalik\SyncTool\Remote\{RunnerFactory, SshAuthResolver};
use KonradMichalik\SyncTool\Update\UpdateChecker;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\{Command, SignalableCommandInterface};
use Symfony\Component\Console\Exception\MissingInputException;
use Symfony\Component\Console\Input\{InputArgument, InputInterface, InputOption, StreamableInputInterface};
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Style\SymfonyStyle;

use function array_is_list;
use function array_key_exists;
use function array_key_first;
use function array_keys;
use function defined;
use function function_exists;
use function is_array;
use function is_string;
use function sprintf;

/**
 * SyncCommand.
 *
 * Deliberately not final: PullCommand and PushCommand are this pipeline with a
 * different endpoint assembly, and they override buildConfig() to provide it.
 * AnonymizeCommand reuses the configuration and replaces execute().
 *
 * @author Konrad Michalik <km@move-elevator.de>
 * @license GPL-3.0-or-later
 */
#[AsCommand(name: 'sync', description: 'Synchronize a database (and optionally files) between systems.')]
class SyncCommand extends Command implements SignalableCommandInterface
{
    // The POSIX numbers, so the optional pcntl extension is not a hard requirement of the package.
    private const int SIGINT = 2;
    private const int SIGTERM = 15;

    protected readonly EnvironmentAssembler $environments;
    private bool $interrupted = false;

    public function __construct(
        protected readonly ConfigResolver $resolver = new ConfigResolver(),
        private readonly ConfigLoader $loader = new ConfigLoader(),
        protected readonly ConfigValidator $validator = new ConfigValidator(),
        private readonly SyncModeResolver $modeResolver = new SyncModeResolver(),
        private readonly SyncSteps $steps = new SyncSteps(),
        ?EnvironmentAssembler $environments = null,
        private readonly SshAuthResolver $sshAuth = new SshAuthResolver(),
        private readonly UpdateChecker $updateChecker = new UpdateChecker(),
    ) {
        $this->environments = $environments ?? new EnvironmentAssembler($resolver);
        parent::__construct();
    }

    /**
     * Without pcntl the application has no signal registry, and subscribing to a
     * signal anyway makes it throw.
     *
     * @return list<int>
     */
    public function getSubscribedSignals(): array
    {
        return function_exists('pcntl_signal') ? [self::SIGINT, self::SIGTERM] : [];
    }

    /**
     * PHP does not unwind on a signal, so the `finally` blocks that remove
     * credential files and staging data only run when the signal becomes an
     * exception. A second signal is the user insisting and ends the run at once.
     */
    public function handleSignal(int $signal, int|false $previousExitCode = 0): int|false
    {
        if ($this->interrupted) {
            return 128 + $signal;
        }

        $this->interrupted = true;

        throw new InterruptedException(sprintf('Interrupted by %s', self::SIGINT === $signal ? 'SIGINT' : 'SIGTERM'));
    }

    protected function configure(): void
    {
        $this
            ->addArgument('origin', InputArgument::OPTIONAL, 'Origin host name from the host file')
            ->addArgument('target', InputArgument::OPTIONAL, 'Target host name from the host file');

        $this->configureSharedOptions();
    }

    /**
     * Every option that is not about which endpoints to use. `pull` and `push`
     * take the same set, they only name their endpoints differently.
     */
    protected function configureSharedOptions(): void
    {
        $this
            ->addOption('config-file', 'f', InputOption::VALUE_REQUIRED, 'Path to a configuration file')
            ->addOption('mute', 'm', InputOption::VALUE_NONE, 'Mute console output')
            ->addOption('yes', 'y', InputOption::VALUE_NONE, 'Skip the import confirmation prompt')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Resolve and report without export/transfer/import')
            ->addOption('reverse', 'r', InputOption::VALUE_NONE, 'Swap origin and target')
            ->addOption('import-file', 'i', InputOption::VALUE_REQUIRED, 'Import from an existing dump file')
            ->addOption('dump-name', null, InputOption::VALUE_REQUIRED, 'Custom dump file name')
            ->addOption('keep-dump', null, InputOption::VALUE_NONE, 'Keep the dump and skip the import')
            ->addOption('clear-database', null, InputOption::VALUE_NONE, 'Drop all tables before import')
            ->addOption('backup-before-import', null, InputOption::VALUE_NONE, 'Dump the target database before it is overwritten')
            ->addOption('tables', null, InputOption::VALUE_REQUIRED, 'Comma-separated list of tables to sync')
            ->addOption('where', null, InputOption::VALUE_REQUIRED, 'WHERE clause for mysqldump')
            ->addOption('additional-dump-options', null, InputOption::VALUE_REQUIRED, 'Extra options for the dump binary')
            ->addOption('type', 't', InputOption::VALUE_REQUIRED, 'Framework: TYPO3|Symfony|Drupal|WordPress|Laravel')
            ->addOption('no-rsync', null, InputOption::VALUE_NONE, 'Disable rsync (use SFTP fallback)')
            ->addOption('use-rsync', null, InputOption::VALUE_NONE, 'No-op: rsync is enabled by default (db-sync-tool compatibility)')
            ->addOption('no-anonymize', null, InputOption::VALUE_NONE, 'Skip the target anonymize rules and import unmasked data')
            ->addOption('no-check-dump', null, InputOption::VALUE_NONE, 'Import without checking the dump for content first')
            ->addOption('with-files', null, InputOption::VALUE_NONE, 'Enable file synchronization alongside the database')
            ->addOption('files-only', null, InputOption::VALUE_NONE, 'Synchronize only files, skip the database')
            ->addOption('files-target', null, InputOption::VALUE_REQUIRED, 'Target path of the first files entry')
            ->addOption('log-file', 'l', InputOption::VALUE_REQUIRED, 'Write log output to a file')
            ->addOption('json-log', null, InputOption::VALUE_NONE, 'Format log output as JSON lines')
            ->addOption('check-for-updates', null, InputOption::VALUE_NONE, 'Check Packagist for a newer release')
            ->addOption('host-file', 'o', InputOption::VALUE_REQUIRED, 'Additional hosts file to merge')
            ->addOption('force-password', null, InputOption::VALUE_NONE, 'Force interactive password authentication')
            ->addOption('use-rsync-options', null, InputOption::VALUE_REQUIRED, 'Additional rsync options')
            ->addOption('output', null, InputOption::VALUE_REQUIRED, 'Output mode: interactive|ci|json|quiet', 'interactive');

        foreach (['origin', 'target'] as $prefix) {
            foreach ([...array_keys(EndpointOverrides::SUFFIX_MAP), ...array_keys(EndpointOverrides::DB_SUFFIX_MAP)] as $suffix) {
                $this->addOption(
                    $prefix.'-'.$suffix,
                    null,
                    InputOption::VALUE_REQUIRED,
                    sprintf('Override %s %s', $prefix, str_replace('-', ' ', $suffix)),
                );
            }
        }

        $this->addOption('target-after-dump', null, InputOption::VALUE_REQUIRED, 'Additional dump to import on the target after the main import');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $progress = new NullSyncProgress();

        try {
            $mode = $this->outputMode($input);
            $reporter = new ConsoleReporter($mode, $io, $output);

            $config = $this->buildConfigReportingDeprecations($input, $output, $reporter);

            if (true === $input->getOption('no-anonymize')) {
                if ([] !== ($config['target']['anonymize'] ?? [])) {
                    $reporter->step('Anonymization skipped (--no-anonymize): the target receives unmasked data.', LogChannel::Warning);
                }
                unset($config['target']['anonymize']);
            }

            $this->validator->validate($config);

            $syncConfig = SyncConfig::fromArray($config);
            $plan = $this->modeResolver->resolve($syncConfig);
            $this->modeResolver->checkForProtection($plan, $syncConfig);

            $reporter->summary(
                $plan->label(),
                $plan->description(),
                $this->describeClient($syncConfig->origin->isRemote(), $syncConfig->origin->host),
                $this->describeClient($syncConfig->target->isRemote(), $syncConfig->target->host),
            );

            if ($syncConfig->checkForUpdates && OutputMode::Interactive === $mode) {
                $this->reportAvailableUpdate($reporter);
            }

            if ($syncConfig->dryRun) {
                $reporter->success('Dry run: configuration resolved and validated, no changes made.');

                return Command::SUCCESS;
            }

            if ($this->needsConfirmation($plan, $syncConfig, $mode, $input->isInteractive())
                && !$this->confirm($io, $input, $this->confirmationQuestion($plan, $syncConfig))
            ) {
                $reporter->success('Aborted by user.');

                return Command::SUCCESS;
            }

            // After the confirmation and after the dry-run exit: a run that is about
            // to be called off, or that never connects, has no business asking for
            // a password.
            $syncConfig = $this->sshAuth->resolve($syncConfig, $plan, $this->passwordPrompt($io, $this->canAnswer($input)));

            $fileLog = new LogWriter($syncConfig->jsonLog, $syncConfig->logFile, static function (string $l): void {});

            $log = static function (string $m, LogChannel $channel = LogChannel::Step) use ($reporter, $fileLog): void {
                $reporter->step($m, $channel);
                $fileLog->log($m);
            };

            $progress = $reporter->progress($this->steps->count($syncConfig, $plan));

            $sync = new Sync(
                runners: new RunnerFactory(log: $log),
                log: $log,
                progress: $progress,
            );

            $sync->run($syncConfig, $plan);

            // The live line confirms the run by finishing; the reporter only steps
            // in when there is no live line to finish.
            $progress->succeed('Synchronization complete');
            $reporter->success('Synchronization complete');

            return Command::SUCCESS;
        } catch (SyncToolException $e) {
            // Anything outside our own hierarchy is left to Symfony; php-progress
            // stops the line from its destructor either way.
            $progress->fail('Synchronization failed');
            $reporter ??= new ConsoleReporter(OutputMode::Interactive, $io, $output);
            $reporter->error($e->getMessage());

            return Command::FAILURE;
        }
    }

    /**
     * @throws ConfigException on an unknown `--output` value
     */
    protected function outputMode(InputInterface $input): OutputMode
    {
        /** @var string|null $outputOption */
        $outputOption = $input->getOption('output');
        $mode = OutputMode::fromString($outputOption);
        // `--quiet` belongs to the application, so it is absent when a command
        // runs standalone.
        if (($input->hasOption('quiet') && true === $input->getOption('quiet')) || true === $input->getOption('mute')) {
            return OutputMode::Quiet;
        }

        return $mode;
    }

    /**
     * @return array<string, mixed>
     */
    protected function buildConfig(InputInterface $input, OutputInterface $output): array
    {
        /** @var string|null $configFile */
        $configFile = $input->getOption('config-file');
        /** @var string|null $origin */
        $origin = $input->getArgument('origin');
        /** @var string|null $target */
        $target = $input->getArgument('target');
        /** @var string|null $hostFile */
        $hostFile = $input->getOption('host-file');

        $nothingRequested = (null === $configFile || '' === $configFile) && (null === $origin || '' === $origin);

        if ($nothingRequested && $this->canAnswer($input)) {
            $picked = $this->askWhatToSync($input, $output);

            if (null !== $picked) {
                return $this->finishConfig($picked, $input, $output);
            }
        }

        return $this->finishConfig($this->baseFromResolution($configFile, $origin, $target, $hostFile), $input, $output);
    }

    /**
     * The notices come out even when resolving fails: an ignored legacy
     * directory is often the reason a config is not found at all.
     *
     * @return array<string, mixed>
     */
    protected function buildConfigReportingDeprecations(InputInterface $input, OutputInterface $output, ConsoleReporter $reporter): array
    {
        try {
            return $this->buildConfig($input, $output);
        } finally {
            foreach ($this->resolver->getDeprecations() as $deprecation) {
                $reporter->step($deprecation, LogChannel::Warning);
            }
        }
    }

    /**
     * The configuration behind an explicit file, a project config name or a pair
     * of host names.
     *
     * @return array<string, mixed>
     */
    protected function baseFromResolution(?string $configFile, ?string $origin, ?string $target, ?string $hostFile): array
    {
        $resolved = $this->resolver->resolve($configFile, $origin, $target, $hostFile);

        if (str_starts_with($resolved->source, 'explicit file') && null !== $resolved->configFile) {
            return $this->loader->load($resolved->configFile);
        }

        $base = $resolved->mergedConfig;

        if ([] !== $resolved->originConfig) {
            $base['origin'] = array_merge($this->asArray($base['origin'] ?? null), $resolved->originConfig);
        }

        if ([] !== $resolved->targetConfig) {
            $base['target'] = array_merge($this->asArray($base['target'] ?? null), $resolved->targetConfig);
        }

        return $base;
    }

    /**
     * Host links, CLI overrides and endpoint flags, applied the same way no
     * matter where the two endpoints came from.
     *
     * @param array<string, mixed> $base
     *
     * @return array<string, mixed>
     */
    protected function finishConfig(array $base, InputInterface $input, OutputInterface $output): array
    {
        $base = $this->applyHostLinks($base);

        $config = array_merge($base, $this->cliOverrides($input, $output));

        $config = $this->applyEndpoint($config, 'origin', $input);
        $config = $this->applyEndpoint($config, 'target', $input);

        /** @var string|null $afterDump */
        $afterDump = $input->getOption('target-after-dump');
        if (null !== $afterDump) {
            $config['target']['after_dump'] = $afterDump;
        }

        /** @var string|null $filesTarget */
        $filesTarget = $input->getOption('files-target');
        if (null !== $filesTarget) {
            $config = $this->applyFilesTarget($config, $filesTarget);
        }

        if (true === ($config['reverse'] ?? false)) {
            $config = $this->swapEndpoints($config);
        }

        return $config;
    }

    /**
     * @return array<string, mixed>
     */
    protected function cliOverrides(InputInterface $input, OutputInterface $output): array
    {
        $overrides = [];

        if ($output->isVerbose()) {
            $overrides['verbose'] = true;
        }
        if (true === $input->getOption('no-rsync')) {
            $overrides['use_rsync'] = false;
        }
        if (true === $input->getOption('no-check-dump')) {
            $overrides['check_dump'] = false;
        }

        $booleanFlags = [
            'mute' => 'mute',
            'yes' => 'yes',
            'reverse' => 'reverse',
            'dry-run' => 'dry_run',
            'keep-dump' => 'keep_dump',
            'clear-database' => 'clear_database',
            'backup-before-import' => 'backup_before_import',
            'with-files' => 'with_files',
            'files-only' => 'files_only',
            'json-log' => 'json_log',
            'force-password' => 'force_password',
            'check-for-updates' => 'check_for_updates',
        ];
        foreach ($booleanFlags as $option => $key) {
            if (true === $input->getOption($option)) {
                $overrides[$key] = true;
            }
        }

        foreach ([
            'import-file' => 'import',
            'dump-name' => 'dump_name',
            'tables' => 'tables',
            'where' => 'where',
            'additional-dump-options' => 'additional_dump_options',
            'type' => 'type',
            'log-file' => 'log_file',
            'use-rsync-options' => 'use_rsync_options',
        ] as $option => $key) {
            $value = $input->getOption($option);
            if (null !== $value) {
                $overrides[$key] = $value;
            }
        }

        return $overrides;
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    protected function swapEndpoints(array $config): array
    {
        $origin = $config['origin'] ?? [];
        $config['origin'] = $config['target'] ?? [];
        $config['target'] = $origin;

        return $config;
    }

    /**
     * The target of the first `files` entry, from the command line. A deployment
     * path that carries a branch or release name is not known when the
     * configuration file is written, so it comes in from outside.
     *
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     *
     * @throws ConfigException when there is no entry to steer
     */
    protected function applyFilesTarget(array $config, string $target): array
    {
        /** @var array<int|string, mixed> $files */
        $files = is_array($config['files'] ?? null) ? $config['files'] : [];
        // Both documented shapes: a flat list, and the legacy `files.config` list.
        $nested = !array_is_list($files) && array_key_exists('config', $files) && is_array($files['config']);
        /** @var array<int|string, mixed> $entries */
        $entries = $nested ? $files['config'] : $files;

        $first = array_key_first($entries);

        if (null === $first || !is_array($entries[$first])) {
            throw new ConfigException('--files-target names the target of a file entry, but the configuration has no "files" entry to apply it to.');
        }

        $entries[$first]['target'] = $target;

        if ($nested) {
            $files['config'] = $entries;
            $config['files'] = $files;
        } else {
            $config['files'] = $entries;
        }

        return $config;
    }

    /**
     * Resolve `link: "@host"` references on origin/target to the linked host's
     * config (merged under any other keys the endpoint already sets).
     *
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    protected function applyHostLinks(array $config): array
    {
        foreach (['origin', 'target'] as $key) {
            $endpoint = $this->asArray($config[$key] ?? null);
            $link = $endpoint['link'] ?? null;

            if (is_string($link) && str_starts_with($link, '@')) {
                unset($endpoint['link']);
                $config[$key] = array_merge($this->resolver->resolveHostLink($link), $endpoint);
            }
        }

        return $config;
    }

    /**
     * Merge an endpoint's config + CLI overrides; leave it absent when empty so
     * the JSON schema never sees an empty array (`[]`) where it expects an object.
     *
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    protected function applyEndpoint(array $config, string $key, InputInterface $input): array
    {
        $merged = $this->mergeEndpoint(
            $this->asArray($config[$key] ?? null),
            EndpointOverrides::build($this->endpointRaw($input, $key)),
        );

        if ([] === $merged) {
            unset($config[$key]);

            return $config;
        }

        $config[$key] = $merged;

        return $config;
    }

    /**
     * @return array<string, mixed>
     */
    protected function asArray(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    /**
     * Without a terminal the question would read EOF and take its "no", ending
     * a run nobody watches with a success that changed nothing.
     *
     * @throws ConfigException when nobody can answer
     */
    protected function confirm(SymfonyStyle $io, InputInterface $input, string $question): bool
    {
        if (!$this->canAnswer($input)) {
            throw new ConfigException('There is no terminal to confirm this run. Pass --yes to proceed.');
        }

        return $io->confirm($question, false);
    }

    /**
     * Called without any hint of what to sync, on a terminal: offer what has been
     * discovered instead of failing. Returns null when there is nothing to offer,
     * which leaves the usual "configuration is missing" path intact.
     *
     * @return array<string, mixed>|null
     */
    private function askWhatToSync(InputInterface $input, OutputInterface $output): ?array
    {
        $choices = $this->environments->syncChoices();

        if ([] === $choices) {
            return null;
        }

        $io = new SymfonyStyle($input, $output);
        /** @var string $chosen */
        $chosen = $io->choice('How should this be synchronized?', array_keys($choices));

        [$kind, $name] = $choices[$chosen];

        return match ($kind) {
            'pull' => $this->environments->assemble($name, true),
            'push' => $this->environments->assemble($name, false),
            default => $this->baseFromResolution(null, $name, null, null),
        };
    }

    /**
     * @return array<string, string|null>
     */
    private function endpointRaw(InputInterface $input, string $prefix): array
    {
        $raw = [];
        foreach ([...array_keys(EndpointOverrides::SUFFIX_MAP), ...array_keys(EndpointOverrides::DB_SUFFIX_MAP)] as $suffix) {
            /** @var string|null $value */
            $value = $input->getOption($prefix.'-'.$suffix);
            $raw[$suffix] = $value;
        }

        return $raw;
    }

    /**
     * @param array<string, mixed> $base
     * @param array<string, mixed> $override
     *
     * @return array<string, mixed>
     */
    private function mergeEndpoint(array $base, array $override): array
    {
        if (isset($override['db'])) {
            $override['db'] = array_merge($this->asArray($base['db'] ?? null), $this->asArray($override['db']));
        }

        return array_merge($base, $override);
    }

    private function describeClient(bool $isRemote, string $host): string
    {
        return $isRemote ? sprintf('remote (%s)', $host) : 'local';
    }

    private function confirmationQuestion(SyncPlan $plan, SyncConfig $syncConfig): string
    {
        $target = $this->describeClient($syncConfig->target->isRemote(), $syncConfig->target->host);

        // keep_dump skips the import (Sync::run), so only the files reach the target.
        $writesDatabase = $plan->writesDatabase($syncConfig) && !$syncConfig->keepDump;
        $writesFiles = $syncConfig->writesFiles();

        return match (true) {
            $writesDatabase && $writesFiles => sprintf('This overwrites the %s database and files. Continue?', $target),
            $writesFiles => sprintf('This overwrites files on the %s system. Continue?', $target),
            default => sprintf('This overwrites the %s database. Continue?', $target),
        };
    }

    /**
     * Opt-in and best-effort: `UpdateChecker` already swallows every network
     * failure and returns null for "nothing to report", so there is nothing
     * here to catch or to let block the run.
     */
    private function reportAvailableUpdate(ConsoleReporter $reporter): void
    {
        $newerVersion = $this->updateChecker->newerVersion('konradmichalik/php-sync-tool', Application::VERSION);

        if (null !== $newerVersion) {
            $reporter->notice(sprintf(
                'A newer php-sync-tool release is available: %s (you have %s). https://github.com/konradmichalik/php-sync-tool/releases',
                $newerVersion,
                Application::VERSION,
            ));
        }
    }

    /**
     * Asking only works with someone there to answer. A non-interactive run keeps
     * the error it always had, which names the endpoint and what it is missing,
     * instead of blocking a deploy on a prompt nobody will see.
     *
     * @return Closure(string): string
     */
    private function passwordPrompt(SymfonyStyle $io, bool $canAnswer): Closure
    {
        return static function (string $endpoint) use ($io, $canAnswer): string {
            if (!$canAnswer) {
                throw new ConfigException(sprintf('No SSH authentication configured for %s. Set ssh_key, password or ssh_agent, or run on a terminal to be asked for a password.', $endpoint));
            }

            $missing = sprintf('No SSH password given for %s. Set ssh_key, password or ssh_agent instead.', $endpoint);
            $question = (new Question(sprintf('SSH password for %s', $endpoint)))->setHidden(true)->setTrimmable(false);

            // Bounded: at EOF Symfony either aborts the question or answers it with
            // an empty string, and the latter made an unbounded retry spin forever.
            for ($attempt = 0; $attempt < 3; ++$attempt) {
                try {
                    // Not trimmable: spaces belong to the password. Only the line ending,
                    // which an untrimmed answer keeps, is removed.
                    $password = rtrim((string) $io->askQuestion($question), "\r\n");
                } catch (MissingInputException $exception) {
                    throw new ConfigException($missing, 0, $exception);
                }

                if ('' !== $password) {
                    return $password;
                }

                $io->warning('The password cannot be empty.');
            }

            throw new ConfigException($missing);
        };
    }

    /**
     * Symfony keeps a run interactive on a piped stdin, so a prompt there waits
     * for an answer nobody can give. A stream set on the input (tests, embedding
     * code) is trusted to answer; otherwise stdin has to be a terminal.
     */
    private function canAnswer(InputInterface $input): bool
    {
        if (!$input->isInteractive()) {
            return false;
        }

        if ($input instanceof StreamableInputInterface && null !== $input->getStream()) {
            return true;
        }

        return defined('STDIN') && stream_isatty(\STDIN);
    }

    /**
     * A confirmation prompt is only warranted for writing modes. `-n`, quiet
     * output and the explicit --yes flag proceed without asking; an interactive
     * run without a terminal is stopped by confirm() instead.
     */
    private function needsConfirmation(SyncPlan $plan, SyncConfig $syncConfig, OutputMode $outputMode, bool $isInteractive): bool
    {
        return $plan->writesTarget($syncConfig)
            && !$syncConfig->yes
            && $isInteractive
            && OutputMode::Quiet !== $outputMode;
    }
}
