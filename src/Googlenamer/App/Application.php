<?php
namespace Edrard\Googlenamer\App;

use Console_CommandLine;
use Edrard\Googlenamer\Config\ConfigLoader;
use Edrard\Googlenamer\DTO\ConfigDto;
use Edrard\Googlenamer\Services\GoogleDriveService;
use Edrard\Googlenamer\Services\StructureChecker;
use Edrard\Googlenamer\Services\NamingPolicyService;
use Edrard\Googlenamer\Services\RenameService;
use Edrard\Googlenamer\Services\EmailNotifier;
use Edrard\Googlenamer\Services\TraversalService;
use Edrard\Googlenamer\DTO\AppStatsDto;
use edrard\Log\MyLog;
use Exception;
use Throwable;

class Application {
    private $lockHandle = null;
    private string $projectRoot;

    private ?string $configPath = null;
    private ?ConfigDto $config = null;
    private ?EmailNotifier $emailNotifier = null;

    public function __construct(string $projectRoot) {
        $this->projectRoot = $projectRoot;
    }

    public function run(): void {
        try {
            $this->acquireLock();

            $options = $this->parseArguments();
            $this->configPath = $options->options['config'] ?? null;
            $this->initLogger($options);

            $this->config = $this->loadConfig($options);
            $services = $this->buildServices($this->config);
            $this->emailNotifier = $services['email'];

            $result = $this->process($services, $this->config);

            $this->printSummary($result);
        } catch (Throwable $e) {
            $this->handleFatalError($e);
        }
    }

    private function acquireLock(): void {
        $runtimeDir = $this->projectRoot . '/runtime';
        if (!is_dir($runtimeDir) && !@mkdir($runtimeDir, 0755, true)) {
            throw new \RuntimeException("Cannot create runtime directory: $runtimeDir");
        }
        $lockFile = $runtimeDir . '/googlenamer.lock';
        $this->lockHandle = @fopen($lockFile, 'c');
        if ($this->lockHandle === false) {
            throw new \RuntimeException("Cannot create lock file: $lockFile");
        }
        if (!flock($this->lockHandle, LOCK_EX | LOCK_NB)) {
            fclose($this->lockHandle);
            fwrite(STDERR, "Another instance is already running." . PHP_EOL);
            exit(1);
        }
    }

    private function parseArguments() {
        $parser = new Console_CommandLine();
        $parser->description = 'Google Drive File Namer and Checker';
        $parser->version = '1.0.0';

        $parser->addOption('config', [
            'short_name'  => '-c',
            'long_name'   => '--config',
            'description' => 'Path to config.json',
            'action'      => 'StoreString',
            'default'     => 'config.json'
        ]);

        $parser->addOption('stdout', [
            'short_name'  => '-s',
            'long_name'   => '--stdout',
            'description' => 'Log to stdout instead of file',
            'action'      => 'StoreTrue'
        ]);

        $parser->addOption('debug', [
            'short_name'  => '-d',
            'long_name'   => '--debug',
            'description' => 'Enable debug logging',
            'action'      => 'StoreTrue'
        ]);

        $parser->addArgument('startFolderId', [
            'description' => 'Google Drive initial start folder ID',
            'optional'    => true
        ]);

        return $parser->parse();
    }

    private function initLogger($options): void {
        if (!class_exists('edrard\Log\MyLog')) {
            throw new Exception("edrard/mylog library not found.");
        }

        $logDir = $this->projectRoot . '/logs';
        if (!is_dir($logDir) && !@mkdir($logDir, 0755, true)) {
            throw new Exception("Cannot create log directory: $logDir");
        }

        $stdoutLog = !empty($options->options['stdout']);
        if ($stdoutLog && class_exists(\edrard\Log\Handlers::class)) {
            MyLog::init($logDir, 'log', \edrard\Log\Handlers::stdout());
        } else {
            MyLog::init($logDir, 'log', []);
        }

        $debugMode = !empty($options->options['debug']);
        if ($debugMode) {
            MyLog::changeType(['debug', 'info', 'warning', 'error', 'critical'], 'log');
        } else {
            MyLog::changeType(['info', 'warning', 'error', 'critical'], 'log');
        }
    }

    private function loadConfig($options): ConfigDto {
        $configPath = $options->options['config'];
        $configLoader = new ConfigLoader();
        $config = $configLoader->load($configPath);

        if (isset($options->args['startFolderId'])) {
            $config->startFolderId = $options->args['startFolderId'];
        }

        if (empty($config->startFolderId)) {
            throw new Exception("Start folder ID is missing. Supply it in config or arguments.");
        }

        return $config;
    }

    private function buildServices(ConfigDto $config): array {
        $driveService = new GoogleDriveService($config->credentialsPath, $config->tokenPath);
        $namingPolicy = new NamingPolicyService();
        $renameService = new RenameService($driveService, $config->dryRun);
        $structureChecker = new StructureChecker($config->structure['folders'] ?? [], $config->structure['files'] ?? []);
        $emailNotifier = new EmailNotifier($config->smtp, $config->adminEmails, $config->dryRun);
        $traversalService = new TraversalService(
            $driveService, 
            $namingPolicy, 
            $renameService, 
            $config->prepend, 
            $config->ignoreFolders, 
            $config->ignoreFolderIds,
            $config->renameMimeTypes
        );

        return [
            'drive' => $driveService,
            'structure' => $structureChecker,
            'email' => $emailNotifier,
            'traversal' => $traversalService
        ];
    }

    private function process(array $services, ConfigDto $config): AppStatsDto {
        MyLog::info("====================================");
        MyLog::info("Starting Google Drive Namer.");
        if ($config->dryRun) {
            MyLog::info("DRY RUN MODE ENABLED");
        }
        MyLog::info("Start Folder ID: " . $config->startFolderId);

        $stats = new AppStatsDto();

        MyLog::info("Fetching level 1 folders from start folder...");
        $level1Items = $services['drive']->getChildren($config->startFolderId);

        $checkResults = [];

        foreach ($level1Items as $l1Item) {
            if (!$l1Item->isFolder) {
                continue;
            }

            $folderName = $l1Item->name;

            $ignoreReason = $services['traversal']->getFolderIgnoreReason($l1Item->id, $folderName);
            if ($ignoreReason === 'id') {
                MyLog::info("SKIP FOLDER: {$l1Item->id} (ignored by id)");
                continue;
            } elseif ($ignoreReason === 'name') {
                MyLog::info("SKIP FOLDER: {$folderName} (ignored by name)");
                continue;
            }

            $stats->level1FoldersProcessed++;
            MyLog::info("--- Processing Level 1 folder: $folderName ---");

            $l1Children = $services['drive']->getChildren($l1Item->id);

            $services['traversal']->fixFolderStructure(
                $l1Children, 
                $config->structure['folders'] ?? [], 
                $config->structureFolderFixes, 
                $config->dryRun
            );

            $checkResult = $services['structure']->check($l1Children);
            $checkResults[$folderName] = $checkResult;

            $services['traversal']->traverseItems($l1Children, $folderName, $stats);
        }

        $services['email']->notifyViolations($checkResults, $stats);

        return $stats;
    }

    private function printSummary(AppStatsDto $stats): void {
        MyLog::info("====================================");
        MyLog::info("SUMMARY REPORT");
        MyLog::info("Level 1 Folders Processed: " . $stats->level1FoldersProcessed);
        MyLog::info("Files Explored: " . $stats->filesExplored);
        MyLog::info("Files Renamed (Structural): " . $stats->renamed);
        MyLog::info("Files Normalized Only (Case/Spaces): " . $stats->normalizedOnly);
        MyLog::info("Files Skipped (Already rules-compliant): " . $stats->skipped);
        MyLog::info("Errors: " . $stats->errors);
        MyLog::info("Folders with Structure Violations: " . $stats->structureViolationsCount);
        MyLog::info("Email Sent: " . ($stats->emailSent ? "YES" : "NO"));
        MyLog::info("====================================");
    }

private function handleFatalError(Throwable $e): void
{
    $msg = "FATAL EXCEPTION: " . $e->getMessage();
    $logged = false;

    if (class_exists(MyLog::class) && method_exists(MyLog::class, 'isInitialized')) {
        try {
            if (MyLog::isInitialized('log')) {
                MyLog::critical($msg);
                $logged = true;
            }
        } catch (\Throwable $ignore) {
            // fallback to STDERR
        }
    }

    if (!$logged) {
        fwrite(STDERR, $msg . PHP_EOL);
    }

    if ($this->emailNotifier !== null && $this->config !== null) {
        try {
            $context = [];
            if ($this->configPath !== null) {
                $context['Config Path'] = $this->configPath;
            }
            $context['Dry Run'] = $this->config->dryRun ? 'YES' : 'NO';

            $this->emailNotifier->notifyFatalError($e, $context);
        } catch (\Throwable $notifyError) {
            $notifyMsg = "FATAL ERROR EMAIL NOTIFICATION FAILED: " . $notifyError->getMessage();
            if ($logged) {
                try {
                    MyLog::error($notifyMsg);
                } catch (\Throwable $ignore) {
                    fwrite(STDERR, $notifyMsg . PHP_EOL);
                }
            } else {
                fwrite(STDERR, $notifyMsg . PHP_EOL);
            }
        }
    }

    exit(1);
}
}
