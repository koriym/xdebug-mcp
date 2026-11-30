<?php

declare(strict_types=1);

namespace Koriym\XdebugMcp;

use Amp\DeferredFuture;
use Amp\Future;
use Amp\Http\HttpStatus;
use Amp\Http\Server\DefaultErrorHandler;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler;
use Amp\Http\Server\Response;
use Amp\Http\Server\SocketHttpServer;
use Amp\Process\Process;
use Amp\Socket\InternetAddress;
use Amp\Socket\ServerSocket;
use Amp\Socket\Socket;
use Amp\Socket\SocketException;
use Amp\TimeoutCancellation;
use Closure;
use Koriym\XdebugMcp\Dbgp\DbgpXml;
use Koriym\XdebugMcp\Exceptions\BreakpointException;
use Koriym\XdebugMcp\Exceptions\DebugSessionException;
use Koriym\XdebugMcp\Exceptions\InvalidArgumentException;
use Koriym\XdebugMcp\Utilities\PathNormalizer;
use Koriym\XdebugMcp\Utilities\PhpCommandParser;
use Koriym\XdebugMcp\Utilities\XdebugEnv;
use Psr\Log\LoggerInterface;
use RuntimeException;
use SimpleXMLElement;
use stdClass;
use Stringable;
use Throwable;

use function Amp\async;
use function Amp\delay;
use function Amp\Socket\listen;
use function array_diff_key;
use function array_filter;
use function array_flip;
use function array_intersect_key;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_merge;
use function array_push;
use function array_replace;
use function array_reverse;
use function array_slice;
use function array_splice;
use function array_unique;
use function array_values;
use function base64_decode;
use function base64_encode;
use function basename;
use function bin2hex;
use function chr;
use function count;
use function date;
use function escapeshellarg;
use function explode;
use function fclose;
use function fgets;
use function file;
use function file_exists;
use function filemtime;
use function filesize;
use function flush;
use function fopen;
use function fwrite;
use function getenv;
use function glob;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_numeric;
use function is_scalar;
use function is_string;
use function json_decode;
use function json_encode;
use function libxml_clear_errors;
use function libxml_get_errors;
use function libxml_use_internal_errors;
use function ltrim;
use function mb_strcut;
use function md5;
use function microtime;
use function ord;
use function parse_str;
use function preg_match;
use function preg_replace;
use function preg_replace_callback;
use function proc_close;
use function proc_open;
use function property_exists;
use function rawurldecode;
use function rawurlencode;
use function realpath;
use function register_shutdown_function;
use function round;
use function serialize;
use function shell_exec;
use function simplexml_load_string;
use function sprintf;
use function str_contains;
use function str_repeat;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strpos;
use function strtolower;
use function strtoupper;
use function substr;
use function trim;
use function usort;

use const DIRECTORY_SEPARATOR;
use const FILE_IGNORE_NEW_LINES;
use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const STDERR;

/**
 * AMP-based Interactive Debugger
 * Streamlined for single-use debugging sessions
 *
 * @codeCoverageIgnore This class requires a live Xdebug daemon connection for meaningful
 *                     testing. All 72 methods involve DBGp protocol communication over
 *                     sockets, XML parsing of Xdebug responses, and async I/O operations.
 *                     Integration tests exist but require specific Xdebug runtime setup.
 *                     Coverage: 1.39% (1/72 methods), 0.71% (9/1266 lines) - remaining
 *                     uncovered code paths require actual debugging sessions.
 * @phpstan-type StackFrame array{function: string, file: string, line: int}
 * @phpstan-type BreakpointRef array{id: string, label: string}
 * @phpstan-type ShallowKeyDiff array{added: array<string, string>, removed: array<string, string>, changed: array<string, array{before: string, after: string}>}
 * @phpstan-type VariableDiffEntry array{change: string, type: string, before?: string, after?: string, keys?: ShallowKeyDiff}
 * @phpstan-type VariableDiff array<string, VariableDiffEntry>
 * @phpstan-type WatchChange array{expression: string, value: string, previous: string|null, reason: string}
 * @phpstan-type DebugBreak array{step: int, stack: list<StackFrame>, breakpoint?: BreakpointRef, variables?: array<string, string>, recording_type?: string, diff?: VariableDiff, watches?: list<WatchChange>}
 * @phpstan-type TraceInfo array{file: string, lines: int, functions: int, max_depth: int, db_queries: int, error?: string}
 * @phpstan-type OutputDebugInfo array{trace_files_found: int, search_patterns: list<string>, latest_file: string|null}
 * @phpstan-type XstepJsonOutput array{'$schema': string, breakpoint?: BreakpointRef, breaks: list<DebugBreak>, trace?: TraceInfo, context?: string, debug?: OutputDebugInfo, debug_port?: int, requested_port?: int}
 * @phpstan-type ShallowJsonValue string|int|float|bool|array<array-key, string|int|float|bool|array<array-key, string|int|float|bool|null>|null>|null
 * @phpstan-type ShallowJsonMap array<array-key, ShallowJsonValue>
 * @see https://xdebug.org/docs/step_debug
 * @see https://xdebug.org/docs/dbgp
 */
final class DebugServer
{
    private const DEFAULT_CONNECTION_TIMEOUT = 30.0;  // Initial connection only
    private const DEFAULT_EXECUTION_TIMEOUT = 3600.0;  // 1 hour for long debugging sessions
    private const DEFAULT_STEP_TIMEOUT = 0.0;  // No timeout for interactive debugging
    private const MAX_STEPS = 100;  // Default maximum steps for step recording
    private const DEFAULT_MAX_VALUE_BYTES = 200;
    private const STACK_CONTEXT_LIMIT = 5;

    /** Nesting levels xstep renders when --max-depth is not given */
    private const DEFAULT_MAX_DEPTH = 3;

    /** Upper bound when stepping out of the injected prepend helper into the target script */
    private const MAX_PRELUDE_STEPS = 200;

    /** Globals Composer's autoloader leaves in the {main} scope */
    private const COMPOSER_GLOBALS = ['$__composer_autoload_files' => true];

    /** @var DeferredFuture<bool>|null */
    private DeferredFuture|null $listenerReady = null;

    /** @var array<string, string|null> Xdebug's own feature values, read once per session */
    private array $sessionFeatures = [];

    /** @var DeferredFuture<bool>|null */
    private DeferredFuture|null $xdebugConnected = null;
    private Socket|null $xdebugSocket = null;
    private ServerSocket|null $server = null;
    private Process|null $process = null;
    private int $transactionId = 1;

    /** Leftover bytes read past a DBGp frame boundary; see readDbgpFrame(). */
    private string $dbgpReadBuffer = '';

    /**
     * The port the listener is actually bound to. Defaults to the configured
     * $debugPort, but falls back to an OS-assigned ephemeral port when that
     * port is already in use, so concurrent sessions don't collide. Every
     * -dxdebug.client_port the spawned PHP receives must use THIS value.
     */
    private int $effectiveDebugPort;
    private string|null $traceFile = null;
    private SocketHttpServer|null $httpServer = null;
    private bool $httpMode = false;
    private bool $shouldExit = false;

    /** @var list<DebugBreak> */
    private array $breaks = [];
    private bool $isDockerCommand = false;
    private bool $stepRecordingOutputDone = false;

    /** A result document describes a run; without a launched target there is nothing to report. */
    private bool $targetLaunched = false;

    /** @var BreakpointRef|null Breakpoint shared by every recorded step; emitted once at top level */
    private array|null $recordedBreakpoint = null;

    /** @var list<array{id: string, label: string, file: string, line: int, condition?: string}> */
    private array $configuredBreakpoints = [];

    /** @var array{id: string, label: string, file: string, line: int, condition?: string}|null */
    private array|null $activeBreakpoint = null;

    /** @param array{command?: list<string>, context?: string, breakpoint?: string, steps?: int, connectionTimeout?: float, executionTimeout?: float, traceOnly?: bool, maxSteps?: int, jsonOutput?: bool, breakpoints?: list<array{file: string, line: int|string, condition?: string}>, readTimeout?: float, watches?: list<string>, pretty?: bool, maxValueBytes?: int|null, maxDepth?: int|null, vars?: list<string>|null, phpBinary?: string, includeVendor?: string|null, stackFrames?: int, firstLineFallback?: bool, followPane?: string|null, onResult?: callable(XstepJsonOutput): void, onRestart?: (callable(): void)|null} $options */
    public function __construct(
        private readonly string $targetScript,
        private readonly int $debugPort,
        private readonly int|null $initialBreakpointLine = null,
        private array $options = [],
        private readonly bool $jsonMode = false,
    ) {
        if (! file_exists($targetScript)) {
            throw new InvalidArgumentException("Script not found: {$targetScript}");
        }

        // Detect Docker/Podman/Kubectl command early for listener configuration
        $command = $options['command'] ?? [];
        $this->isDockerCommand = ContainerHelper::isContainerCommand($command);

        // Until the listener actually binds, the effective port is the
        // configured one. startXdebugListener() may replace it with an
        // ephemeral port if $debugPort is already taken.
        $this->effectiveDebugPort = $debugPort;

        // Note: existing-session diagnostics (lsof) are deferred until a bind
        // actually fails (see startXdebugListener()), instead of running on
        // every construction — avoids startup cost and lsof-missing failures
        // on containers/Windows.

        // Register shutdown handler to ensure cleanup
        register_shutdown_function([$this, 'emergencyCleanup']);
    }

    /**
     * Start the debug session with 3 parallel tasks
     */
    public function __invoke(): void
    {
        $this->listenerReady = new DeferredFuture();
        $this->xdebugConnected = new DeferredFuture();

        $this->log('🚀 Starting AMP Interactive Debugger');
        $this->log("📁 Target: {$this->targetScript}");
        $this->log("🔌 Debug port: {$this->debugPort}");

        // 3 parallel tasks (Opus pattern)
        $tasks = [
            'listener' => async(fn () => $this->startXdebugListener()),
            'executor' => async(fn () => $this->executeTargetScript()),
            'handler' => async(fn () => $this->handleDebugSession()),
        ];

        try {
            // Future\await() (unlike awaitAll()) throws on the first task
            // failure, so listener-bind collisions, connection timeouts, and
            // spawn errors are no longer silently discarded. Tasks that finish
            // successfully call gracefulExit(0) themselves (see
            // performDebugSequence()/startConsoleSession()), which exits the
            // process before this call can return, so the success path is
            // unaffected.
            Future\await($tasks);
        } catch (Throwable $e) {
            $this->log('❌ Debug session failed: ' . $e->getMessage());

            // Cleanup must still run (socket/process teardown, and JSON output
            // in --json mode), but we must NOT force exit(0): that masked every
            // failure as success. Run cleanup, then let the exception propagate
            // so bin/xstep surfaces a non-zero exit + stderr message.
            $this->emergencyCleanup();

            throw new DebugSessionException('Debug session failed', 0, $e);
        }

        // All tasks completed without the process having already exited via a
        // task-internal gracefulExit(0) (e.g. traceOnly mode never reaches
        // here). Normal successful completion.
        $this->gracefulExit(0);
    }

    /**
     * Bind the listener, preferring the configured port but falling back to an
     * OS-assigned ephemeral port when it is already in use.
     *
     * The fixed port keeps working as the documented default (and the
     * session-key isolation story with IDEs), while the fallback lets two
     * xdebug-mcp sessions run concurrently instead of the second one silently
     * failing on "Address already in use".
     */
    private function listenOnAvailablePort(string $listenAddress): ServerSocket
    {
        try {
            return listen("{$listenAddress}:{$this->debugPort}");
        } catch (SocketException) {
            // Configured port busy (another xdebug-mcp session or an IDE). Emit
            // a best-effort diagnostic, then bind an ephemeral port so this
            // session can still run alongside the other one.
            $this->logExistingSessions();
            $this->log("⚠️ Port {$this->debugPort} in use; binding an ephemeral port instead");

            return listen("{$listenAddress}:0");
        }
    }

    /**
     * Start Xdebug listener with timeout
     */
    private function startXdebugListener(): void
    {
        try {
            // Use 0.0.0.0 for Docker to allow connections from containers
            // Use 127.0.0.1 for local commands for security
            $listenAddress = $this->isDockerCommand ? '0.0.0.0' : '127.0.0.1';
            $this->server = $this->listenOnAvailablePort($listenAddress);

            $address = $this->server->getAddress();
            $this->effectiveDebugPort = $address instanceof InternetAddress
                ? $address->getPort()
                : $this->debugPort;

            $this->log("📡 Listener ready on {$listenAddress}:{$this->effectiveDebugPort}");
            $this->log('⏳ Waiting for Xdebug connection...');

            // Notify listener ready (Opus pattern)
            $this->listenerReady?->complete(true);

            // Accept connection with timeout
            $connectionTimeout = $this->options['connectionTimeout'] ?? self::DEFAULT_CONNECTION_TIMEOUT;
            $cancellation = new TimeoutCancellation($connectionTimeout);
            $socket = $this->server?->accept($cancellation);

            if (! $socket instanceof Socket) {
                throw new SocketException(sprintf(
                    'No Xdebug connection within %.1f seconds',
                    $connectionTimeout,
                ));
            }

            $this->log('✅ Xdebug connected!');
            $this->xdebugSocket = $socket;
            // Fresh connection: discard any bytes buffered for a prior socket.
            $this->dbgpReadBuffer = '';

            // Close server socket after accepting connection
            $this->server?->close();
            $this->server = null;

            // Read init packet
            $this->log('📨 Reading initial Xdebug packet...');
            try {
                $initData = $this->readDbgpFrame($socket);
                $this->log('📨 Session initialized: ' . substr($initData, 0, 100) . '...');
            } catch (Throwable $e) {
                $this->log('⚠️ Init packet read warning: ' . $e->getMessage());
                // Continue anyway
            }

            // Notify connection established
            $this->xdebugConnected?->complete(true);
        } catch (Throwable $e) {
            if ($this->listenerReady && ! $this->listenerReady->isComplete()) {
                $this->listenerReady->error($e);
            }

            if ($this->xdebugConnected && ! $this->xdebugConnected->isComplete()) {
                $this->xdebugConnected->error($e);
            }

            throw $e;
        }
    }

    /**
     * Execute target script with Xdebug enabled
     */
    private function executeTargetScript(): void
    {
        try {
            // Wait for listener ready
            $cancellation = new TimeoutCancellation(3.0);
            $this->listenerReady?->getFuture()->await($cancellation);

            // Check if custom command is provided
            if (isset($this->options['command']) && $this->options['command'] !== []) {
                $command = $this->options['command'];

                // Check if this is a Docker/Podman/Kubectl command
                $isDockerCommand = ContainerHelper::isContainerCommand($command);

                if ($isDockerCommand) {
                    // Docker command: Find PHP position and inject Xdebug arguments
                    $phpIndex = ContainerHelper::findPhpCommandIndex($command);
                    if ($phpIndex === false) {
                        throw new RuntimeException('PHP command not found in Docker command. Expected format: docker ... php script.php');
                    }

                    $scriptName = basename($this->targetScript, '.php');
                    $traceFile = '/tmp/trace-%t-' . $scriptName . '.xt';

                    // Build Xdebug arguments - use runtime-specific client host
                    $clientHost = ContainerHelper::getContainerClientHost($command);
                    $xdebugArgs = [
                        '-dxdebug.mode=debug,trace',
                        '-dxdebug.start_with_request=yes',
                        '-dxdebug.client_host=' . $clientHost,
                        '-dxdebug.client_port=' . $this->effectiveDebugPort,
                        '-dxdebug.output_dir=/tmp',
                        '-dxdebug.trace_output_name=trace-%s',
                        '-dxdebug.trace_format=1',
                        '-dxdebug.use_compression=0',
                        '-dxdebug.log=/tmp/xdebug.log',
                        '-dxdebug.log_level=7',
                        '-dxdebug.connect_timeout_ms=5000',
                        '-dmemory_limit=1G',
                        '-derror_reporting=E_ERROR',
                        '-dlog_errors=1',
                        '-derror_log=/tmp/php.log',
                    ];

                    // Insert Xdebug arguments after PHP command
                    foreach (array_reverse($xdebugArgs) as $arg) {
                        array_splice($command, $phpIndex + 1, 0, [$arg]);
                    }

                    // Insert environment variables after 'run' or 'exec' for Docker
                    // XDEBUG_MODE=debug is required because environment variable has higher priority than -d flags
                    $envInsertIndex = ContainerHelper::findDockerEnvInsertIndex($command);
                    if ($envInsertIndex !== false) {
                        // Insert in reverse order since each splice shifts indices
                        array_splice($command, $envInsertIndex, 0, ['-e', 'XDEBUG_SESSION=xdebug-mcp']);
                        array_splice($command, $envInsertIndex, 0, ['-e', 'XDEBUG_MODE=debug']);
                    } else {
                        $this->log('⚠️  Warning: Could not find insertion point for environment variables. Xdebug may not connect properly.');
                    }

                    $cmd = implode(' ', $command);
                    $this->traceFile = $traceFile;
                } elseif (PhpCommandParser::isPhpBinary($command[0])) {
                    // Local PHP command
                    XdebugEnv::noticeIfInherited('debug,trace');

                    $scriptName = basename($this->targetScript, '.php');
                    $traceFile = '/tmp/trace-%t-' . $scriptName . '.xt';

                    $phpBinary = ($this->options['phpBinary'] ?? '') !== ''
                        ? (string) $this->options['phpBinary']
                        : $command[0];

                    // Probe the binary that will actually run: an extension built
                    // for this interpreter cannot be loaded into another PHP.
                    $xdebugFlag = XdebugFinder::getXdebugFlag($phpBinary);
                    $xdebugPart = $xdebugFlag !== '' ? $xdebugFlag . ' ' : '';

                    // The prepend helper is written for this interpreter's PHP
                    // version, so it is only safe on a same-version target.
                    $prependPart = XdebugFinder::canUseHostHelpers($phpBinary)
                        ? '-dauto_prepend_file=' . escapeshellarg(__DIR__ . '/prepend_trace.php') . ' '
                        : '';
                    $includeVendorEnv = ($this->options['includeVendor'] ?? null) !== null
                        ? 'XDEBUG_MCP_INCLUDE_VENDOR=' . escapeshellarg((string) $this->options['includeVendor']) . ' '
                        : '';

                    $cmd = sprintf(
                        'XDEBUG_SESSION=xdebug-mcp ' . XdebugEnv::shellPrefix('debug,trace') . '%s%s %s'
                        . '-dxdebug.mode=debug,trace '
                        . '-dxdebug.start_with_request=yes '
                        . '-dxdebug.client_host=127.0.0.1 '
                        . '-dxdebug.client_port=%d '
                        . '-dxdebug.trace_output_name=trace-%%s '
                        . '-dxdebug.trace_format=1 '
                        . '-dxdebug.use_compression=0 '
                        . '-dxdebug.log=/tmp/xdebug.log '
                        . '-dxdebug.log_level=7 '
                        . '-dxdebug.connect_timeout_ms=5000 '
                        . '-dmemory_limit=1G '
                        . '-derror_reporting=E_ERROR '
                        . '-dlog_errors=1 '
                        . '-derror_log=/tmp/php.log '
                        . '%s'
                        . '%s',
                        $includeVendorEnv,
                        escapeshellarg($phpBinary),
                        $xdebugPart,
                        $this->effectiveDebugPort,
                        $prependPart,
                        implode(' ', array_map(escapeshellarg(...), array_slice($command, 1))),
                    );
                    $this->traceFile = $traceFile;
                } else {
                    throw new RuntimeException('Custom command must start with a PHP binary or be a Docker/Podman/Kubectl command');
                }
            } else {
                // Default: simple script execution
                XdebugEnv::noticeIfInherited('debug,trace');

                $scriptName = basename($this->targetScript, '.php');
                $traceFile = '/tmp/trace-%t-' . $scriptName . '.xt';

                // Honor an optional PHP-binary override.
                $phpBinary = ($this->options['phpBinary'] ?? '') !== ''
                    ? (string) $this->options['phpBinary']
                    : 'php';

                // Probe the binary that will actually run: an extension built
                // for this interpreter cannot be loaded into another PHP.
                $xdebugFlag = XdebugFinder::getXdebugFlag($phpBinary);
                $xdebugPart = $xdebugFlag !== '' ? $xdebugFlag . ' ' : '';
                // The prepend helper is written for this interpreter's PHP
                // version, so it is only safe on a same-version target.
                $prependPart = XdebugFinder::canUseHostHelpers($phpBinary)
                    ? '-dauto_prepend_file=' . escapeshellarg(__DIR__ . '/prepend_trace.php') . ' '
                    : '';
                $includeVendorEnv = ($this->options['includeVendor'] ?? null) !== null
                    ? 'XDEBUG_MCP_INCLUDE_VENDOR=' . escapeshellarg((string) $this->options['includeVendor']) . ' '
                    : '';

                $cmd = sprintf(
                    'XDEBUG_SESSION=xdebug-mcp ' . XdebugEnv::shellPrefix('debug,trace') . '%s%s %s'
                    . '-dxdebug.mode=debug,trace '
                    . '-dxdebug.start_with_request=yes '
                    . '-dxdebug.client_host=127.0.0.1 '
                    . '-dxdebug.client_port=%d '
                    . '-dxdebug.trace_output_name=trace-%%s '
                    . '-dxdebug.trace_format=1 '
                    . '-dxdebug.use_compression=0 '
                    . '-dxdebug.log=/tmp/xdebug.log '
                    . '-dxdebug.log_level=7 '
                    . '-dxdebug.connect_timeout_ms=5000 '
                    . '%s'
                    . '%s',
                    $includeVendorEnv,
                    escapeshellarg($phpBinary),
                    $xdebugPart,
                    $this->effectiveDebugPort,
                    $prependPart,
                    escapeshellarg($this->targetScript),
                );
                $this->traceFile = $traceFile;
            }

            $this->log('🚀 Executing target script');
            $this->log("Command: {$cmd}");

            // Execute with AMP Process
            $this->process = Process::start($cmd);
            $this->targetLaunched = true;
            $this->log('📋 Process started, PID: ' . $this->process->getPid());

            // An interactive session lasts as long as the user stays at the prompt, so only xstep gets a time limit.
            $cancellation = $this->options['traceOnly'] ?? false
                ? new TimeoutCancellation($this->options['executionTimeout'] ?? self::DEFAULT_EXECUTION_TIMEOUT)
                : null;
            $exitCode = $this->process?->join($cancellation);
            if ($exitCode !== 0) {
                $this->log("⚠️ Script exited with code: {$exitCode}");
            }
        } catch (Throwable $e) {
            $this->log('❌ Script execution error: ' . $e->getMessage());

            throw $e;
        }
    }

    /**
     * Handle interactive debug session
     */
    private function handleDebugSession(): void
    {
        try {
            // Wait for connection
            $cancellation = new TimeoutCancellation(30.0);
            $this->xdebugConnected?->getFuture()->await($cancellation);

            $this->log('🎯 Starting debug session');

            // Demo debug sequence
            $this->performDebugSequence();
        } catch (Throwable $e) {
            $this->log('❌ Debug session error: ' . $e->getMessage());

            throw $e;
        }
    }

    /**
     * Perform step-by-step trace debugging sequence
     */
    private function performDebugSequence(): void
    {
        try {
            $this->log('🔍 Starting step trace debugging session');

            // Set up conditional breakpoints if provided
            $this->setupConditionalBreakpoints();

            // Check if exit-on-break mode
            if ($this->options['traceOnly'] ?? false) {
                // Check if Step Recording is enabled in exit-on-break mode
                if (isset($this->options['maxSteps']) && $this->options['maxSteps'] > 0) {
                    $this->processStepRecordingBreakpoints();
                } else {
                    $this->processMultipleBreakpoints();
                }

                $this->gracefulExit(0);

                return; // Never reached, but explicit for readability
            }

            // Interactive mode: stop at the first breakpoint, or at the target's first line when none is set
            $hasBreakpoint = $this->configuredBreakpoints !== [];
            if (! $hasBreakpoint && ($this->options['breakpoints'] ?? []) !== []) {
                $this->say('❌ None of the requested breakpoints could be set');
                $this->gracefulExit(1);

                return;
            }

            $response = $hasBreakpoint ? $this->sendCommand('run') : $this->stepToTargetScript();

            if ($this->isExecutionComplete($response)) {
                $this->say($hasBreakpoint ? '✅ Script finished without reaching a breakpoint' : '✅ Script completed immediately');
                $this->gracefulExit(0);

                return;
            }

            if (! ($this->options['maxSteps'] ?? 0)) {
                $this->displayCurrentState();
            }

            // Check if Step Recording mode is enabled
            if (isset($this->options['maxSteps']) && $this->options['maxSteps'] > 0) {
                $this->log("🎬 Starting Step Recording mode with {$this->options['maxSteps']} steps");
                $steps = $this->performStepTrace();

                if ($this->jsonMode) {
                    // Add steps data to the breaks array for JSON output
                    $this->breaks = array_merge($this->breaks, $steps);
                } else {
                    $this->gracefulExit(0);
                }
            } else {
                // Start interactive debugging session
                $this->startInteractiveSession();
            }
        } catch (Throwable $e) {
            $this->say('❌ Debug sequence error: ' . $e->getMessage());
        }
    }

    /**
     * Perform step-by-step tracing with variable inspection for Step Recording
     * Records variable state at each step for AI analysis
     *
     * @return list<DebugBreak>
     */
    private function performStepTrace(): array
    {
        $stepCount = 0;
        $recordedCount = 0;
        $maxSteps = $this->options['maxSteps'] ?? self::MAX_STEPS;
        $steps = [];
        $previousVariables = []; // Store previous state for diff comparison

        /** @var list<string> $watches */
        $watches = $this->options['watches'] ?? [];
        $hasWatches = $watches !== [];
        /** @var array<string, string> $previousWatchValues */
        $previousWatchValues = [];

        // When watches are active, maxSteps limits recorded steps (not executed steps)
        // Use a separate safety cap for executed steps to prevent infinite loops
        $maxExecutedSteps = $hasWatches ? $maxSteps * 10 : $maxSteps;

        $watchInfo = $hasWatches ? ' with watch filtering (' . count($watches) . ' expressions)' : '';
        $this->log("🚶 Starting step-by-step execution trace with differential recording (max {$maxSteps} steps){$watchInfo}");

        while (true) {
            $stepCount++;

            // Get current position and variables
            $this->say("--- Step {$stepCount} ---");

            try {
                $stackResponse = $this->getStack();
            } catch (Throwable $e) {
                $this->log('⚠️ Error getting stack: ' . $e->getMessage());
                break;
            }

            $stackFrames = $this->parseStackFrames($stackResponse);
            if ($stackFrames === []) {
                $this->log('⚠️ No stack info available, execution may have completed');
                break;
            }

            $topFrame = $stackFrames[0];
            $location = [
                'file' => $topFrame['file'],
                'line' => $topFrame['line'],
            ];
            $breakpoint = $this->breakpointReferenceForLocation($location);

            $currentVariables = $this->selectRecordedVariables($this->getCurrentVariables());

            // Evaluate watch expressions if active
            $watchData = [];
            $watchChanged = false;
            if ($hasWatches) {
                $currentWatchValues = [];
                foreach ($watches as $expr) {
                    $currentWatchValues[$expr] = $this->evaluateWatchExpression($expr);
                }

                if ($stepCount === 1) {
                    // First step: always record with "initial" reason
                    $watchChanged = true;
                    foreach ($currentWatchValues as $expr => $value) {
                        $watchData[] = $this->createWatchChange($expr, $value, null, 'initial');
                    }
                } else {
                    // Subsequent steps: compare with previous values
                    foreach ($currentWatchValues as $expr => $value) {
                        $previous = $previousWatchValues[$expr] ?? '<unavailable>';

                        // Transition from available to unavailable → out_of_scope
                        if ($value === '<unavailable>' && $previous !== '<unavailable>') {
                            $watchChanged = true;
                            $watchData[] = $this->createWatchChange($expr, $value, $previous, 'out_of_scope');
                            continue;
                        }

                        // Skip if both unavailable
                        if ($value === '<unavailable>') {
                            continue;
                        }

                        // Value changed
                        if ($value === $previous) {
                            continue;
                        }

                        $watchChanged = true;
                        $watchData[] = $this->createWatchChange(
                            $expr,
                            $value,
                            $previous !== '<unavailable>' ? $previous : null,
                            'changed',
                        );
                    }
                }

                $previousWatchValues = $currentWatchValues;
            }

            // Implement differential recording (like video compression)
            if ($stepCount === 1) {
                // First frame: record all variables (full state)
                $variablesToRecord = $currentVariables;
                $variableDiff = [];
                $recordingType = 'full';
                $previousVariables = $currentVariables;
            } else {
                // Subsequent frames: record only differences (diff state)
                $variableDiff = $this->buildVariableDiff($previousVariables, $currentVariables);
                $variablesToRecord = [];

                // Find new or changed variables
                foreach ($currentVariables as $name => $value) {
                    if (isset($previousVariables[$name]) && $previousVariables[$name] === $value) {
                        continue;
                    }

                    $variablesToRecord[$name] = $value;
                }

                // Find deleted variables
                foreach (array_keys($previousVariables) as $name) {
                    if (isset($currentVariables[$name])) {
                        continue;
                    }

                    $variablesToRecord[$name] = '[DELETED]';
                }

                $recordingType = 'diff';
                $previousVariables = $currentVariables;
            }

            // When watches are active, only record steps where watched values changed
            if ($hasWatches && ! $watchChanged) {
                $this->log("Step {$stepCount}: {$location['file']}:{$location['line']} (watch unchanged, skipped)");

                // Still step into next instruction even when skipping recording
                $this->log('👣 Step into...');
                $stepResponse = $this->stepInto();

                if ($this->isExecutionComplete($stepResponse)) {
                    $this->say("✅ Execution completed after {$stepCount} steps");
                    if ($this->jsonMode || ($this->options['jsonOutput'] ?? false)) {
                        array_push($this->breaks, ...$steps);
                        $this->outputStepRecordingResults();
                    }

                    break;
                }

                // Safety cap for executed steps (prevents infinite loops)
                if ($stepCount >= $maxExecutedSteps) {
                    $this->say("⚠️ Maximum executed steps ({$maxExecutedSteps}) reached, stopping execution");
                    if ($this->jsonMode || ($this->options['jsonOutput'] ?? false)) {
                        array_push($this->breaks, ...$steps);
                        $this->outputStepRecordingResults();
                    }

                    break;
                }

                continue;
            }

            // Record the step (breakpoint is identical across steps, captured once)
            $this->recordedBreakpoint ??= $breakpoint;
            $step = $this->createRecordedBreak(
                $stepCount,
                $stackFrames,
                $variablesToRecord,
                $recordingType,
                $variableDiff,
                $hasWatches ? $watchData : [],
            );
            $steps[] = $step;
            $recordedCount++;

            if ($this->jsonMode) {
                $changeCount = count($variablesToRecord);
                $type = $recordingType === 'full' ? 'full state' : 'changes only';
                $watchNote = $hasWatches ? ', watch changed' : '';
                $this->log("Step {$stepCount}: {$location['file']}:{$location['line']} ({$changeCount} variables, {$type}{$watchNote})");
            } else {
                $this->displayStackInfo($stackResponse);
                $title = $recordingType === 'full'
                    ? "Step {$stepCount} Variables (Full State)"
                    : "Step {$stepCount} Variables (Changes Only)";
                $this->displayVariableArray($variablesToRecord, $title);
            }

            if ($recordedCount >= $maxSteps) {
                $this->say("⚠️ Maximum recorded steps ({$maxSteps}) reached, stopping execution");

                // Output JSON results immediately when step limit is reached
                if ($this->jsonMode || ($this->options['jsonOutput'] ?? false)) {
                    array_push($this->breaks, ...$steps);
                    $this->outputStepRecordingResults();
                }

                break;
            }

            // Step into next instruction
            $this->log('👣 Step into...');
            $stepResponse = $this->stepInto();

            // Check if execution completed
            if ($this->isExecutionComplete($stepResponse)) {
                $this->say("✅ Execution completed after {$stepCount} steps");

                // Output JSON results immediately when execution completes
                if ($this->jsonMode || ($this->options['jsonOutput'] ?? false)) {
                    array_push($this->breaks, ...$steps);
                    $this->outputStepRecordingResults();
                }

                break;
            }

            // Small delay for readability in interactive mode
            if ($this->jsonMode) {
                continue;
            }

            delay(0.1);
        }

        return $steps;
    }

    /** @return WatchChange */
    private function createWatchChange(string $expression, string $value, string|null $previous, string $reason): array
    {
        return [
            'expression' => $expression,
            'value' => $value,
            'previous' => $previous,
            'reason' => $reason,
        ];
    }

    /**
     * @param list<StackFrame>      $stackFrames
     * @param array<string, string> $variables
     * @param VariableDiff          $variableDiff
     * @param list<WatchChange>     $watchData
     *
     * @return DebugBreak
     */
    private function createRecordedBreak(
        int $step,
        array $stackFrames,
        array $variables,
        string $recordingType,
        array $variableDiff,
        array $watchData,
    ): array {
        // location and function are dropped: both duplicate stack[0]. breakpoint is
        // identical across steps and emitted once at the top level (see outputStepRecordingResults).
        $debugBreak = [
            'step' => $step,
            'stack' => array_slice($stackFrames, 0, $this->getStackFrameLimit()),
            'recording_type' => $recordingType,
        ];

        // Full frames carry the complete snapshot; diff frames are reconstructable
        // from the `diff` entries, so the duplicate `variables` map is omitted.
        if ($recordingType !== 'diff') {
            $debugBreak['variables'] = $variables;
        }

        if ($variableDiff !== []) {
            $debugBreak['diff'] = $variableDiff;
        }

        if ($watchData !== []) {
            $debugBreak['watches'] = $watchData;
        }

        return $debugBreak;
    }

    /**
     * Process Step Recording in exit-on-break mode
     * Combines breakpoint processing with step recording
     */
    private function processStepRecordingBreakpoints(): void
    {
        $maxSteps = $this->options['maxSteps'] ?? self::MAX_STEPS;
        $this->log("🎬 exit-on-break mode with Step Recording ({$maxSteps} steps)");

        try {
            // `xback` documents a location even without `--break`, where there
            // is nothing for `run` to stop at; stepping lands on the first
            // executable line. Opt-in: `xstep --steps` without a breakpoint
            // keeps running to completion as before.
            $hasBreakpoint = ($this->options['breakpoints'] ?? []) !== [] || $this->initialBreakpointLine !== null;
            $stepToFirstLine = ! $hasBreakpoint && ($this->options['firstLineFallback'] ?? false);
            $response = $stepToFirstLine
                ? $this->stepToTargetScript()
                : $this->sendCommand('run');

            if ($this->didBreak($response)) {
                $this->log('🎯 Breakpoint hit, starting Step Recording...');
                $breakLocation = $this->extractLocationDataFromBreakResponse($response);
                $this->activeBreakpoint = $breakLocation !== null
                    ? $this->resolveBreakpointForLocation($breakLocation)
                    : null;

                // Perform step recording from the breakpoint
                $steps = $this->performStepTrace();

                // Store results for JSON output
                $this->breaks = array_merge($this->breaks, $steps);

                $this->log('✅ Step Recording completed: ' . count($steps) . ' steps recorded');

                // JSON output will be handled by performStepTrace() when needed
            } else {
                $this->log('⚠️ No breakpoint hit, execution completed normally');
            }
        } catch (Throwable $e) {
            $this->log('❌ Step Recording error: ' . $e->getMessage());
        }
    }

    /**
     * Step out of the injected auto_prepend helper into the code being debugged.
     *
     * The first step lands inside the helper, which is tooling, not user code.
     * Stepping over its lines leaves it without descending into the functions
     * it calls. The helper is identified by its full path: a target script that
     * happens to share its basename would otherwise look like the destination.
     *
     * @return string The break response outside the helper, or the last response seen
     */
    private function stepToTargetScript(): string
    {
        $prependHelper = realpath(__DIR__ . '/prepend_trace.php');
        $response = $this->sendCommand('step_into');

        for ($i = 0; $i < self::MAX_PRELUDE_STEPS; $i++) {
            if (! $this->didBreak($response) || $prependHelper === false) {
                return $response;
            }

            $file = $this->extractFilePathFromBreakResponse($response);
            if ($file === null || $file !== $prependHelper) {
                return $response;
            }

            $response = $this->sendCommand('step_over');
        }

        return $response;
    }

    /**
     * Full local path of the break location, as opposed to the basename that
     * extractLocationDataFromBreakResponse() reports for display.
     */
    private function extractFilePathFromBreakResponse(string $response): string|null
    {
        try {
            $useErrors = libxml_use_internal_errors(true);
            libxml_clear_errors();
            $xml = simplexml_load_string(DbgpXml::sanitize($response));
            libxml_clear_errors();
            libxml_use_internal_errors($useErrors);
            if (! $xml) {
                return null;
            }

            $xml->registerXPathNamespace('xdebug', 'https://xdebug.org/dbgp/xdebug');
            $messages = $xml->xpath('//xdebug:message');
            if (! is_array($messages) || $messages === []) {
                return null;
            }

            $filename = str_replace('file://', '', (string) $messages[0]['filename']);

            return realpath($filename) ?: $filename;
        } catch (Throwable $e) {
            $this->log('❌ Error parsing break location: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * Build a DBGp command line, including the trailing NUL terminator.
     *
     * Every param is rendered as "-{key} {value}" EXCEPT the special "--" key,
     * which DBGp reserves for a data segment (typically a base64-encoded
     * expression) and which must be rendered as a literal "-- {value}" — never
     * "-{key} {value}" (that would produce the "--- {value}" triple-dash that
     * Xdebug rejects with a parse error). See eval's usage of "--" in
     * evaluateExpression() for the established convention
     * this reuses.
     *
     * @param array<string, string|int> $params
     */
    private static function buildDbgpCommand(string $command, int $transactionId, array $params): string
    {
        $fullCommand = "{$command} -i {$transactionId}";

        foreach ($params as $key => $value) {
            if ($key === '--') {
                $fullCommand .= " -- {$value}";

                continue;
            }

            $fullCommand .= " -{$key} {$value}";
        }

        return $fullCommand . "\0";
    }

    /**
     * Send a DBGp command and wait for the response
     *
     * @param array<string, string|int> $params
     */
    private function sendCommand(string $command, array $params = []): string
    {
        if (! $this->isConnected() || ! $this->xdebugSocket instanceof Socket) {
            throw new RuntimeException('No active Xdebug connection');
        }

        // Additional check for connection readability
        if (! $this->xdebugSocket->isReadable()) {
            throw new RuntimeException('Xdebug connection lost or not readable');
        }

        // Build full command with transaction ID
        $transactionId = $this->getNextTransactionId();
        $fullCommand = self::buildDbgpCommand($command, $transactionId, $params);

        try {
            $this->xdebugSocket->write($fullCommand);
        } catch (Throwable $writeError) {
            throw new RuntimeException('Failed to write to stream: ' . $writeError->getMessage(), 0, $writeError);
        }

        try {
            $response = $this->readDbgpFrame($this->xdebugSocket);

            // Check for error in response
            if (str_contains($response, '<error')) {
                $this->log("⚠️ Command '{$command}' returned error");
                if (preg_match('/<message>([^<]+)<\/message>/', $response, $matches)) {
                    $this->log("  Error message: {$matches[1]}");
                }
            }

            return $response;
        } catch (Throwable $e) {
            $this->log("⚠️ Error receiving response for '{$command}' (ID: {$transactionId}): " . $e->getMessage());

            return '';
        }
    }

    /**
     * Get next transaction ID atomically
     */
    private function getNextTransactionId(): int
    {
        return $this->transactionId++;
    }

    /**
     * Check if connected to Xdebug
     */
    public function isConnected(): bool
    {
        return $this->xdebugSocket instanceof Socket
            && ! $this->xdebugSocket->isClosed()
            && $this->xdebugSocket->isWritable();
    }

    /**
     * Normalise a path by resolving . and .. segments.
     * Compatible with phar:// and other stream wrappers unlike realpath().
     */
    private function normalisePath(string $path): string
    {
        return PathNormalizer::normalise($path);
    }

    /**
     * Convert file path to properly encoded file:// URI
     */
    private function toFileUri(string $path): string
    {
        $real = $this->normalisePath($path);

        // Handle Windows paths
        if (DIRECTORY_SEPARATOR === '\\') {
            $real = str_replace('\\', '/', $real);
            if (preg_match('/^([a-zA-Z]):\/(.*)$/', $real, $m)) {
                $drive = strtoupper($m[1]) . ':/';
                $rest = $m[2];
                $parts = explode('/', $rest);
                $encoded = array_map(rawurlencode(...), $parts);

                return 'file:///' . $drive . implode('/', $encoded);
            }
        }

        // POSIX: encode each segment
        $parts = explode('/', ltrim($real, '/'));
        $encoded = array_map(rawurlencode(...), $parts);

        return 'file:///' . implode('/', $encoded);
    }

    /**
     * Set breakpoint
     *
     * A conditional breakpoint is sent as DBGp type "conditional" with the PHP
     * expression base64-encoded in the "--" data segment (the same convention
     * evaluateExpression() uses for eval). The "-o" flag is the unrelated
     * hit-condition operator (">=", "==", "%") and must never carry the
     * expression: doing so puts raw, unescaped PHP source (potentially
     * containing spaces) directly on the DBGp command line, which Xdebug
     * rejects with a parse error.
     *
     * @throws BreakpointException If Xdebug rejects the breakpoint_set command.
     */
    private function setBreakpoint(string $filename, int $line, string|null $condition = null): string
    {
        $fileUri = $this->toFileUri($filename);
        $trimmedCondition = $condition !== null ? trim($condition) : '';

        $params = [
            't' => $trimmedCondition !== '' ? 'conditional' : 'line',
            's' => 'enabled',
            'f' => $fileUri,
            'n' => $line,
        ];

        // A conditional expression travels base64-encoded in the "--" data
        // segment, not as the "-o" hit-condition operator.
        if ($trimmedCondition !== '') {
            $params['--'] = base64_encode($trimmedCondition);
        }

        $response = $this->sendCommand('breakpoint_set', $params);

        // sendCommand() returns '' on a read failure/connection drop. Without
        // this guard an empty response would slip past the <error> check and
        // the id="..." regex and return the 'unknown' sentinel, recording a
        // breakpoint that was never actually set.
        if ($response === '') {
            throw new BreakpointException(
                "No response from Xdebug when setting breakpoint at {$filename}:{$line}",
            );
        }

        if (str_contains($response, '<error')) {
            $message = 'Xdebug rejected breakpoint_set';
            if (preg_match('/<message>([^<]+)<\/message>/', $response, $matches)) {
                $message = $matches[1];
            }

            $this->log("⚠️ Breakpoint error: {$message}");

            throw new BreakpointException(
                "Failed to set breakpoint at {$filename}:{$line}: {$message}",
            );
        }

        // Parse breakpoint ID from response
        if (preg_match('/id="([^"]*)"/', $response, $matches)) {
            $breakpointId = $matches[1];
            $conditionText = $condition ? " (condition: {$condition})" : '';
            $this->log("✅ Breakpoint set: {$filename}:{$line}{$conditionText} [ID: {$breakpointId}]");

            return $breakpointId;
        }

        return 'unknown';
    }

    /**
     * Set up conditional breakpoints from options
     */
    private function setupConditionalBreakpoints(): void
    {
        if (! isset($this->options['breakpoints'])) {
            return;
        }

        $this->configuredBreakpoints = [];
        $index = 0;
        foreach ($this->options['breakpoints'] as $breakpoint) {
            $index++;
            $file = $breakpoint['file'];
            $line = (int) $breakpoint['line'];
            $condition = $breakpoint['condition'] ?? null;

            // A single rejected breakpoint (e.g. a duplicate file:line, DBGp
            // error code 200) must NOT abort the whole session: setBreakpoint()
            // throws BreakpointException, so we catch it per-breakpoint, warn on
            // stderr (stdout stays reserved for JSON output), and keep setting
            // the remaining breakpoints. Letting it propagate would leave the
            // Xdebug-paused child hanging until DEFAULT_EXECUTION_TIMEOUT.
            try {
                $breakpointId = $this->setBreakpoint($file, $line, $condition);
            } catch (BreakpointException $e) {
                fwrite(STDERR, "xstep: warning: {$e->getMessage()}\n");

                continue;
            }

            $breakpointMetadata = [
                'id' => $breakpointId,
                'label' => $this->makeBreakpointLabel($file, $line, $condition, $index),
                'file' => $file,
                'line' => $line,
            ];
            if ($condition !== null && $condition !== '') {
                $breakpointMetadata['condition'] = $condition;
            }

            $this->configuredBreakpoints[] = $breakpointMetadata;
        }
    }

    private function makeBreakpointLabel(string $file, int $line, string|null $condition, int $index): string
    {
        $label = "bp{$index} " . basename($file) . ":{$line}";
        if ($condition !== null && $condition !== '') {
            $label .= " if {$condition}";
        }

        return $label;
    }

    /**
     * @param array{file: string, line: int} $location
     *
     * @return array{id: string, label: string}
     */
    private function breakpointReferenceForLocation(array $location): array
    {
        $breakpoint = $this->activeBreakpoint ?? $this->resolveBreakpointForLocation($location);
        if ($breakpoint !== null) {
            return [
                'id' => $breakpoint['id'],
                'label' => $breakpoint['label'],
            ];
        }

        return [
            'id' => 'unknown',
            'label' => "{$location['file']}:{$location['line']}",
        ];
    }

    /**
     * @param array{file: string, line: int} $location
     *
     * @return array{id: string, label: string, file: string, line: int, condition?: string}|null
     */
    private function resolveBreakpointForLocation(array $location): array|null
    {
        foreach ($this->configuredBreakpoints as $breakpoint) {
            if ((int) $breakpoint['line'] !== $location['line']) {
                continue;
            }

            if (basename($breakpoint['file']) !== $location['file']) {
                continue;
            }

            return $breakpoint;
        }

        return null;
    }

    /**
     * Continue execution
     */
    private function continueExecution(): string
    {
        $this->log('🔄 Sending continue command...');
        $response = $this->sendCommand('run');

        if ($response !== '' && $response !== '0') {
            $this->log('✅ Continue response: ' . substr($response, 0, 100) . '...');
        } else {
            $this->log('⚠️ Continue response was empty');
        }

        return $response;
    }

    /**
     * Step over
     */
    private function stepOver(): string
    {
        $response = $this->sendCommand('step_over');
        if ($response !== '' && $response !== '0') {
            $this->log('✅ Step over completed');
        }

        return $response;
    }

    /**
     * Step into
     */
    private function stepInto(): string
    {
        $response = $this->sendCommand('step_into');
        if ($response !== '' && $response !== '0') {
            $this->log('✅ Step into completed');
        }

        return $response;
    }

    /**
     * Step out
     */
    private function stepOut(): string
    {
        $response = $this->sendCommand('step_out');
        if ($response !== '' && $response !== '0') {
            $this->log('✅ Step out completed');
        }

        return $response;
    }

    /**
     * Get stack trace
     */
    private function getStack(): string
    {
        return $this->sendCommand('stack_get');
    }

    /**
     * Get variables (local context)
     */
    private function getVariables(): string
    {
        return $this->sendCommand('context_get', ['c' => '0']);  // 0 = locals
    }

    /**
     * Evaluate expression
     */
    private function evaluateExpression(string $expression): string
    {
        // For simple variables, use property_get instead of eval
        if (preg_match('/^\$\w+$/', $expression)) {
            return $this->sendCommand('property_get', ['n' => $expression]);
        }

        // For array access like $items[0], $data['key'], $items[0][name], or $items[0][1] (multi-dimensional), use property_get
        if (preg_match('/^\$\w+(\[[\w\'"]+\])+$/', $expression)) {
            return $this->sendCommand('property_get', ['n' => $expression]);
        }

        // For complex expressions, use eval with proper encoding
        $encoded = base64_encode($expression);

        return $this->sendCommand('eval', ['--' => $encoded]);
    }

    /**
     * Evaluate a watch expression and return its string value
     *
     * @return string The evaluated value as a string, or '<unavailable>' on error
     */
    private function evaluateWatchExpression(string $expression): string
    {
        try {
            $response = $this->withRenderFeatures(fn (): string => $this->evaluateExpression($expression));
            if ($response === '' || str_contains($response, '<error')) {
                return '<unavailable>';
            }

            $xml = $this->parseXmlResponse($response);
            if (! $xml) {
                return '<unavailable>';
            }

            // Handle property_get response
            $prop = $xml->property ?? ($xml->children()[0] ?? null);
            if ($prop === null) {
                return '<unavailable>';
            }

            $encoding = (string) ($prop['encoding'] ?? '');
            $value = (string) $prop;

            if ($encoding === 'base64') {
                $value = $this->toValidUtf8(base64_decode($value));
            }

            $type = (string) ($prop['type'] ?? 'string');

            // Format the value with type context
            if ($type === 'string') {
                return $this->truncateVariableDisplay("'" . $value . "'");
            }

            if ($type === 'null') {
                return 'null';
            }

            if ($type === 'bool') {
                return $value === '1' || strtolower($value) === 'true' ? 'true' : 'false';
            }

            if ($type === 'array' || $type === 'object') {
                $contentHash = $this->getWatchContentHash($prop);
                if ($contentHash !== null) {
                    if ($type === 'array') {
                        $numChildren = (string) ($prop['numchildren'] ?? '0');

                        return 'array(' . $numChildren . ')#' . $contentHash;
                    }

                    $className = (string) ($prop['classname'] ?? 'object');

                    return 'object: ' . $className . '#' . $contentHash;
                }

                // Fallback without hash
                if ($type === 'array') {
                    $numChildren = (string) ($prop['numchildren'] ?? '0');

                    return 'array(' . $numChildren . ')';
                }

                $className = (string) ($prop['classname'] ?? 'object');

                return 'object: ' . $className;
            }

            // int, float, or other types
            return $value !== '' ? $value : '<unavailable>';
        } catch (Throwable) {
            return '<unavailable>';
        }
    }

    /** Hashes the rendered value, so a change anywhere within the rendering depth alters the hash. */
    private function getWatchContentHash(SimpleXMLElement $prop): string|null
    {
        if ((int) ($prop['numchildren'] ?? 0) === 0) {
            return null;
        }

        return substr(md5(serialize($this->renderProperty($prop))), 0, 8);
    }

    /**
     * Check if response indicates breakpoint hit
     */
    private function didBreak(string $resp): bool
    {
        // <response ... status="break" ...> のときに true
        return $resp !== '' && str_contains($resp, 'status="break"');
    }

    /**
     * Finalize trace when breakpoint is hit
     */
    private function finalizeTraceOnBreak(): string|null
    {
        // いま開いているトレースを閉じて、ファイル名を返す
        $code = base64_encode('return function_exists("xdebug_stop_trace") ? xdebug_stop_trace() : null;');
        $resp = $this->sendCommand('eval', ['--' => $code]);
        $xml  = $this->parseXmlResponse($resp);
        if (! $xml || (! property_exists($xml, 'property') || $xml->property === null)) {
            return null;
        }

        $prop   = $xml->property;
        $value  = (string) $prop;
        $value  = (string) ($prop['encoding'] ?? '') === 'base64' ? base64_decode($value) : $value;
        $path   = trim($value);

        // すぐ次の区間のために再開しておくと連続収集が楽
        $restart = base64_encode('return function_exists("xdebug_start_trace") ? xdebug_start_trace() : null;');
        $this->sendCommand('eval', ['--' => $restart]);

        return $path !== '' ? $path : null;
    }

    /**
     * Enable HTTP API mode instead of interactive console
     */
    public function enableHttpMode(int|null $httpPort = null): void
    {
        $this->httpMode = true;
        $port = $httpPort ?: $this->effectiveDebugPort + 100; // Default: debug port + 100

        // Create simple logger for AMP SocketHttpServer
        $logger = new class implements LoggerInterface {
            public function emergency(string|Stringable $message, array $context = []): void
            {
                $this->log('EMERGENCY', $message, $context);
            }

            public function alert(string|Stringable $message, array $context = []): void
            {
                $this->log('ALERT', $message, $context);
            }

            public function critical(string|Stringable $message, array $context = []): void
            {
                $this->log('CRITICAL', $message, $context);
            }

            public function error(string|Stringable $message, array $context = []): void
            {
                $this->log('ERROR', $message, $context);
            }

            public function warning(string|Stringable $message, array $context = []): void
            {
                $this->log('WARNING', $message, $context);
            }

            public function notice(string|Stringable $message, array $context = []): void
            {
                $this->log('NOTICE', $message, $context);
            }

            public function info(string|Stringable $message, array $context = []): void
            {
                $this->log('INFO', $message, $context);
            }

            public function debug(string|Stringable $message, array $context = []): void
            {
                $this->log('DEBUG', $message, $context);
            }

            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $levelStr = is_string($level) ? $level : (is_int($level) || is_float($level) ? (string) $level : 'UNKNOWN');
                fwrite(STDERR, "[HTTP-Server] [{$levelStr}] {$message}\n");
            }
        };

        // Create HTTP server
        $this->httpServer = SocketHttpServer::createForDirectAccess($logger);
        $this->httpServer->expose("127.0.0.1:{$port}");

        $this->log("🌐 HTTP API enabled on port {$port}");
    }

    /**
     * Start interactive debugging session - console or HTTP mode
     */
    private function startInteractiveSession(): void
    {
        if ($this->httpMode) {
            $this->startHttpSession();
        } else {
            $this->startConsoleSession();
        }
    }

    /**
     * Start HTTP-based debugging session
     */
    private function startHttpSession(): void
    {
        $this->log('🌐 Starting HTTP debugging session');
        $this->log('Available endpoints: /debug/step, /debug/variables, /debug/continue, /debug/quit');

        $requestHandler = $this->createHttpRequestHandler();
        $errorHandler = new DefaultErrorHandler();
        $this->httpServer?->start($requestHandler, $errorHandler);

        // Keep server running (until quit is called)
        while ($this->httpServer && ! $this->shouldExit) {
            delay(0.1);
        }
    }

    /**
     * Start console-based debugging session (original)
     */
    private function startConsoleSession(): void
    {
        $this->log('🎮 Starting interactive debugging session');
        $this->say('Available commands: s(tep), o(ver), out, c(ontinue), p <var>, bt, l(ist), r(estart), claude, q(uit)');

        while (true) {
            $this->displayPrompt();
            $input = $this->readUserInputWithTimeout();

            if ($input === null) {
                $this->say('Input closed, exiting');
                $this->gracefulExit(0);

                return;
            }

            $command = trim($input);
            if ($command === '') {
                continue;
            }

            if ($this->executeUserCommand($command)) {
                $this->outputTraceFile();
                $this->gracefulExit(0);

                return; // Never reached, but explicit for readability
            }
        }
    }

    /**
     * Create HTTP request handler for debug API
     */
    private function createHttpRequestHandler(): RequestHandler
    {
        return new class ($this) implements RequestHandler {
            public function __construct(private readonly DebugServer $debugServer)
            {
            }

            public function handleRequest(Request $request): Response
            {
                $path = $request->getUri()->getPath();
                $method = $request->getMethod();

                // CORS headers for development
                $headers = [
                    'Content-Type' => 'application/json',
                    'Access-Control-Allow-Origin' => '*',
                    'Access-Control-Allow-Methods' => 'GET, POST, OPTIONS',
                    'Access-Control-Allow-Headers' => 'Content-Type',
                ];

                // Handle OPTIONS preflight
                if ($method === 'OPTIONS') {
                    return new Response(HttpStatus::OK, $headers, '');
                }

                try {
                    $result = match ($path) {
                        '/debug/step' => $this->handleDebugStep(),
                        '/debug/over' => $this->handleDebugOver(),
                        '/debug/out' => $this->handleDebugOut(),
                        '/debug/continue' => $this->handleDebugContinue(),
                        '/debug/variables' => $this->handleDebugVariables($request),
                        '/debug/backtrace' => $this->handleDebugBacktrace(),
                        '/debug/quit' => $this->handleDebugQuit(),
                        '/debug/status' => $this->handleDebugStatus(),
                        default => [
                            'error' => 'Endpoint not found',
                            'available' => [
                                '/debug/step',
                                '/debug/over',
                                '/debug/out',
                                '/debug/continue',
                                '/debug/variables',
                                '/debug/backtrace',
                                '/debug/quit',
                                '/debug/status',
                            ],
                        ],
                    };

                    return new Response(
                        HttpStatus::OK,
                        $headers,
                        json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT),
                    );
                } catch (Throwable $e) {
                    $error = [
                        'error' => $e->getMessage(),
                        'endpoint' => $path,
                        'method' => $method,
                    ];

                    return new Response(
                        HttpStatus::INTERNAL_SERVER_ERROR,
                        $headers,
                        json_encode($error, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT),
                    );
                }
            }

            /** @return array{command: string, success: bool, location: string, should_exit: bool} */
            private function handleDebugStep(): array
            {
                $success = $this->debugServer->handleStepCommand();

                return [
                    'command' => 'step',
                    'success' => $success,
                    'location' => $this->debugServer->getCurrentLocation(),
                    'should_exit' => $success,
                ];
            }

            /** @return array{command: string, success: bool, location: string, should_exit: bool} */
            private function handleDebugOver(): array
            {
                $success = $this->debugServer->handleStepOverCommand();

                return [
                    'command' => 'over',
                    'success' => $success,
                    'location' => $this->debugServer->getCurrentLocation(),
                    'should_exit' => $success,
                ];
            }

            /** @return array{command: string, success: bool, location: string, should_exit: bool} */
            private function handleDebugOut(): array
            {
                $success = $this->debugServer->handleStepOutCommand();

                return [
                    'command' => 'out',
                    'success' => $success,
                    'location' => $this->debugServer->getCurrentLocation(),
                    'should_exit' => $success,
                ];
            }

            /** @return array{command: string, success: bool, location: string, should_exit: bool} */
            private function handleDebugContinue(): array
            {
                $success = $this->debugServer->handleContinueCommand();

                return [
                    'command' => 'continue',
                    'success' => $success,
                    'location' => $this->debugServer->getCurrentLocation(),
                    'should_exit' => $success,
                ];
            }

            /** @return array{command: string, variable: string, result: array<string, string>|string|null} */
            private function handleDebugVariables(Request $request): array
            {
                // Get variable name from query parameter or request body
                $query = $request->getUri()->getQuery();
                parse_str($query, $params);
                $rawVar = $params['var'] ?? '';
                $variable = is_string($rawVar) ? $rawVar : '';

                if ($variable !== '') {
                    // Get specific variable value using existing methods
                    $variables = $this->debugServer->getCurrentVariables();
                    $result = $variables[$variable] ?? null;
                } else {
                    // Get all variables
                    $result = $this->debugServer->getCurrentVariables();
                }

                return [
                    'command' => 'variables',
                    'variable' => $variable,
                    'result' => $result,
                ];
            }

            /** @return array{command: string, result: list<string>} */
            private function handleDebugBacktrace(): array
            {
                return [
                    'command' => 'backtrace',
                    'result' => $this->debugServer->getBacktraceResult(),
                ];
            }

            /** @return array{command: string, success: bool, message: string} */
            private function handleDebugQuit(): array
            {
                $this->debugServer->setShouldExit(true);

                return [
                    'command' => 'quit',
                    'success' => true,
                    'message' => 'Debug session terminated',
                ];
            }

            /** @return array{status: string, connected: bool, location: string, available_commands: list<string>} */
            private function handleDebugStatus(): array
            {
                return [
                    'status' => 'active',
                    'connected' => $this->debugServer->isConnected(),
                    'location' => $this->debugServer->getCurrentLocation(),
                    'available_commands' => ['step', 'over', 'out', 'continue', 'variables', 'backtrace', 'quit'],
                ];
            }
        };
    }

    /**
     * Display debugger prompt
     */
    private function displayPrompt(): void
    {
        if ($this->jsonMode) {
            return;
        }

        echo '(Xdebug) ';
        flush();
    }

    /**
     * Read user input from stdin (blocking)
     */
    private function readUserInputWithTimeout(): string|null
    {
        // Use blocking read from STDIN - let the user interact normally
        $handle = fopen('php://stdin', 'r');
        if ($handle === false) {
            return null;
        }

        $input = fgets($handle);
        fclose($handle);

        return $input !== false ? $input : null;
    }

    /**
     * Output trace file information when session ends
     */
    private function outputTraceFile(): void
    {
        // Look for trace files with various patterns
        $patterns = [
            '/tmp/trace.*.xt',  // Default Xdebug pattern
            '/tmp/trace-*-' . basename($this->targetScript, '.php') . '.xt',  // Our custom pattern
            '/tmp/trace-*.xt',  // Any trace file pattern
        ];

        $allTraceFiles = [];
        foreach ($patterns as $pattern) {
            $files = glob($pattern);
            if (! $files) {
                continue;
            }

            array_push($allTraceFiles, ...$files);
        }

        if ($allTraceFiles !== []) {
            // Remove duplicates and sort by modification time, get the most recent
            $allTraceFiles = array_unique($allTraceFiles);
            usort($allTraceFiles, static fn ($a, $b): int => filemtime($b) - filemtime($a));
            $latestTrace = $allTraceFiles[0];
            // For exit-on-break mode: simple message with filename and size for AI analysis
            if ($this->options['traceOnly'] ?? false) {
                if (file_exists($latestTrace)) {
                    $fileLines = file($latestTrace, FILE_IGNORE_NEW_LINES);
                    $lines = $fileLines !== false ? count($fileLines) : 0;
                    $size = filesize($latestTrace);
                    $sizeKB = round($size / 1024, 1);
                    if ($this->options['jsonOutput'] ?? false) {
                        // JSON output for AI consumption
                        $commandParts = $this->options['command'] ?? ['php', $this->targetScript];
                        $escapedCommandParts = array_map(escapeshellarg(...), $commandParts);
                        $command = implode(' ', $escapedCommandParts);

                        echo json_encode([
                            'trace_file' => $latestTrace,
                            'lines' => $lines,
                            'size' => $sizeKB,
                            'command' => $command,
                        ], JSON_THROW_ON_ERROR) . "\n";
                    } else {
                        $this->say("📊 Trace file generated up to conditional breakpoint: {$latestTrace} ({$lines} lines, {$sizeKB}KB)");
                    }
                } elseif ($this->options['jsonOutput'] ?? false) {
                    echo json_encode([
                        'trace_file' => $latestTrace,
                        'lines' => 0,
                        'size' => 0,
                        'command' => implode(' ', $this->options['command'] ?? ['php', $this->targetScript]),
                    ], JSON_THROW_ON_ERROR) . "\n";
                } else {
                    $this->say("📊 Trace file generated up to conditional breakpoint: {$latestTrace}");
                }
            } else {
                // For interactive mode: show detailed info
                $this->say("📈 Trace file available: {$latestTrace}");
                if (file_exists($latestTrace)) {
                    $fileLines = file($latestTrace, FILE_IGNORE_NEW_LINES);
                    $lines = $fileLines !== false ? count($fileLines) : 0;
                    $size = filesize($latestTrace);
                    $this->say("📊 Trace contains {$lines} lines ({$size} bytes)");
                }

                $this->say('✅ Debug session complete');
            }
        } elseif (! ($this->options['traceOnly'] ?? false)) {
            $this->say('⚠️ No trace file found');
            $this->say('💡 Trace files are typically saved as /tmp/trace.*.xt');
            $this->say('✅ Debug session complete');
        }
    }

    /**
     * Execute user command and return true if session should exit
     */
    private function executeUserCommand(string $command): bool
    {
        $parts = explode(' ', $command, 2);
        $cmd = strtolower($parts[0]);
        $args = $parts[1] ?? '';

        switch ($cmd) {
            case 's':
            case 'step':
                return $this->handleStepCommand();

            case 'o':
            case 'over':
                return $this->handleStepOverCommand();

            case 'out':
                return $this->handleStepOutCommand();

            case 'c':
            case 'continue':
                return $this->handleContinueCommand();

            case 'p':
            case 'print':
                $this->handlePrintCommand($args);

                return false;

            case 'bt':
            case 'backtrace':
                $this->handleBacktraceCommand();

                return false;

            case 'l':
            case 'list':
                $this->handleListCommand();

                return false;

            case 'q':
            case 'quit':
                $this->log('🔚 Exiting debugger');

                return true;

            case 'r':
            case 'restart':
                $this->handleRestartCommand();

                return false;

            case 'claude':
                $this->handleClaudeCommand($args);

                return false;

            case 'h':
            case 'help':
                $this->displayHelp();

                return false;

            default:
                $this->say("❌ Unknown command: {$cmd}. Type 'h' for help.");

                return false;
        }
    }

    /**
     * Handle step command
     */
    public function handleStepCommand(): bool
    {
        $this->log('👣 Stepping into next instruction...');

        try {
            $response = $this->stepInto();

            // Note: Trace finalization disabled as it causes eval parse errors
            // Trace is already enabled via Xdebug configuration and continues throughout debug session

            if ($this->isExecutionComplete($response)) {
                $this->say('✅ Execution completed');

                return true;
            }

            // Display current state after step
            $this->displayCurrentState();

            return false;
        } catch (Throwable $e) {
            $this->say('⚠️ Step command encountered error: ' . $e->getMessage());

            // Check if this is a connection error (broken pipe, connection closed, etc.)
            if (
                str_contains($e->getMessage(), 'Broken pipe')
                || str_contains($e->getMessage(), 'Connection closed')
                || str_contains($e->getMessage(), 'Failed to write to stream')
            ) {
                $this->say('🔚 Debug session ended due to connection issues');

                return true; // End session gracefully
            }

            // Try to recover only for non-connection errors
            if ($this->isConnected()) {
                $this->say('🔄 Connection still active, trying continue to next executable line...');
                try {
                    $response = $this->continueExecution();
                    if ($this->isExecutionComplete($response)) {
                        $this->say('✅ Execution completed');

                        return true;
                    }

                    $this->displayCurrentState();

                    return false;
                } catch (Throwable $retryException) {
                    $this->say('❌ Recovery failed: ' . $retryException->getMessage());
                }
            }

            $this->say('🔚 Debug session ended due to connection issues');

            return true;
        }
    }

    /**
     * Handle step over command
     */
    public function handleStepOverCommand(): bool
    {
        $this->log('👣 Stepping over current instruction...');

        try {
            $response = $this->stepOver();

            if ($this->isExecutionComplete($response)) {
                $this->say('✅ Execution completed');

                return true;
            }

            // Display current state after step
            $this->displayCurrentState();

            return false;
        } catch (Throwable $e) {
            $this->say('⚠️ Step over command encountered error: ' . $e->getMessage());

            // Check if this is a connection error
            if (
                str_contains($e->getMessage(), 'Broken pipe')
                || str_contains($e->getMessage(), 'Connection closed')
                || str_contains($e->getMessage(), 'Failed to write to stream')
            ) {
                $this->say('🔚 Debug session ended due to connection issues');

                return true;
            }

            // Try to recover only for non-connection errors
            if ($this->isConnected()) {
                $this->say('🔄 Connection still active, trying continue to next executable line...');
                try {
                    $response = $this->continueExecution();
                    if ($this->isExecutionComplete($response)) {
                        $this->say('✅ Execution completed');

                        return true;
                    }

                    $this->displayCurrentState();

                    return false;
                } catch (Throwable $retryException) {
                    $this->say('❌ Recovery failed: ' . $retryException->getMessage());
                }
            }

            $this->say('🔚 Debug session ended due to connection issues');

            return true;
        }
    }

    /**
     * Handle step out command
     */
    public function handleStepOutCommand(): bool
    {
        $this->log('👣 Stepping out of current function...');

        try {
            $response = $this->stepOut();

            if ($this->isExecutionComplete($response)) {
                $this->say('✅ Execution completed');

                return true;
            }

            // Display current state after step out
            $this->displayCurrentState();

            return false;
        } catch (Throwable $e) {
            $this->say('⚠️ Step out command encountered error: ' . $e->getMessage());

            // Check if this is a connection error
            if (
                str_contains($e->getMessage(), 'Broken pipe')
                || str_contains($e->getMessage(), 'Connection closed')
                || str_contains($e->getMessage(), 'Failed to write to stream')
            ) {
                $this->say('🔚 Debug session ended due to connection issues');

                return true;
            }

            // Try to recover only for non-connection errors
            if ($this->isConnected()) {
                $this->say('🔄 Connection still active, trying continue to next executable line...');
                try {
                    $response = $this->continueExecution();
                    if ($this->isExecutionComplete($response)) {
                        $this->say('✅ Execution completed');

                        return true;
                    }

                    $this->displayCurrentState();

                    return false;
                } catch (Throwable $retryException) {
                    $this->say('❌ Recovery failed: ' . $retryException->getMessage());
                }
            }

            $this->say('🔚 Debug session ended due to connection issues');

            return true;
        }
    }

    /**
     * Handle continue command
     */
    public function handleContinueCommand(): bool
    {
        $this->log('▶️ Continuing execution...');
        $response = $this->continueExecution();

        // Check if we hit a breakpoint and finalize trace
        if ($this->didBreak($response)) {
            $path = $this->finalizeTraceOnBreak();
            if ($path !== null) {
                $this->log("📊 Trace finalized at break: {$path}");
            }
        }

        if ($this->isExecutionComplete($response)) {
            $this->say('✅ Execution completed');

            return true;
        }

        $this->log('⏸️ Stopped (breakpoint or end)');
        $this->displayCurrentState();

        return false;
    }

    /**
     * Handle print variable command
     */
    private function handlePrintCommand(string $variable): void
    {
        if ($variable === '') {
            $this->say('❌ Usage: p <variable_name>');

            return;
        }

        $this->log("🔍 Evaluating: {$variable}");
        try {
            $result = $this->evaluateExpression($variable);

            // Parse and format the result
            $xml = $this->parseXmlResponse($result);
            if ($xml instanceof SimpleXMLElement) {
                $this->displayPropertyResult($xml, $variable);
            } else {
                $this->say("📋 Raw result: {$result}");
            }
        } catch (Throwable $e) {
            $this->say("❌ Error evaluating '{$variable}': " . $e->getMessage());
        }
    }

    /**
     * Display property result from XML
     */
    private function displayPropertyResult(SimpleXMLElement $xml, string $variable): void
    {
        // Check for error first
        if (property_exists($xml, 'error') && $xml->error !== null) {
            $errorMsg = (string) $xml->error->message;
            $this->say("❌ Error: {$errorMsg}");

            return;
        }

        // Handle property response
        if (! property_exists($xml, 'property') || $xml->property === null) {
            return;
        }

        $property = $xml->property;
        $type = (string) $property['type'];
        $encoding = (string) ($property['encoding'] ?? '');
        $rawValue = (string) $property;

        $value = $encoding === 'base64' ? base64_decode($rawValue) : $rawValue;

        if ($type === 'array' || $type === 'object') {
            $childCount = count($property->property ?? []);
            $this->say("📋 {$variable} ({$type}[{$childCount}]):");

            // Show ALL elements for AI client - no pagination needed
            if ($childCount > 0) {
                foreach ($property->property as $child) {
                    $childName = (string) $child['name'];
                    $childType = (string) $child['type'];
                    $childEncoding = (string) ($child['encoding'] ?? '');
                    $childRawValue = (string) $child;
                    $childValue = $childEncoding === 'base64' ? base64_decode($childRawValue) : $childRawValue;

                    if ($childType === 'string') {
                        $childValue = '"' . $childValue . '"';
                    }

                    $this->say("  [{$childName}] ({$childType}): {$childValue}");
                }
            }
        } else {
            $displayValue = $this->formatVariableValue($value, $type);
            $this->say("📋 {$variable} ({$type}): {$displayValue}");
        }
    }

    /**
     * Stop the target and hand over to onRestart, which starts the same xrepl again.
     */
    private function handleRestartCommand(): void
    {
        $restart = $this->options['onRestart'] ?? null;
        if ($restart === null) {
            $this->say('❌ Restart is not available here');

            return;
        }

        $this->say('🔄 Restarting from the beginning');
        // Stop before cleanup's detach, which would let the script run on to its end.
        // Xdebug skips the rest of the script but still runs shutdown functions and
        // destructors; the kill cannot reach a PHP inside a container.
        try {
            $this->sendCommand('stop');
        } catch (Throwable) {
            // Connection already gone; the kill below still stops a local target.
        }

        // Closing here keeps cleanup from waiting on detach until those shutdown functions finish
        $this->xdebugSocket?->close();
        $this->process?->kill();
        $this->emergencyCleanup();
        $restart();
        $this->say('❌ Restart failed');
        $this->gracefulExit(1);
    }

    /**
     * Handle backtrace command
     */
    private function handleBacktraceCommand(): void
    {
        $this->say('📋 Call stack:');
        $stackInfo = $this->getStack();
        $this->displayStackInfo($stackInfo);
    }

    /**
     * Handle list command
     */
    private function handleListCommand(): void
    {
        if (! $this->isConnected()) {
            $this->say('📄 Cannot list: Debug session ended');

            return;
        }

        $this->say('📄 Current location:');
        $this->displayCurrentState();
    }

    /**
     * Display help information
     */
    private function displayHelp(): void
    {
        $this->say('🆘 Available commands:');
        $this->say('  s, step     - Execute next line (step into)');
        $this->say('  o, over     - Execute next line (step over)');
        $this->say('  out         - Step out of current function');
        $this->say('  c, continue - Continue execution');
        $this->say('  p <var>     - Print variable value');
        $this->say('  bt          - Show backtrace');
        $this->say('  l, list     - Show current location');
        $this->say('  claude      - Analyze execution trace with AI');
        $this->say('  r, restart  - Run the script again from the beginning');
        $this->say('  q, quit     - Exit debugger');
        $this->say('  h, help     - Show this help');
    }

    /**
     * Display current execution state
     */
    private function displayCurrentState(): void
    {
        // Skip display if connection is not available
        if (! $this->isConnected()) {
            $this->say('📍 Cannot display state: Connection not available');

            return;
        }

        try {
            // Get and display stack info
            $stackInfo = $this->getStack();
            if ($stackInfo !== '') {
                $this->displayStackInfo($stackInfo);
            }
        } catch (Throwable $e) {
            $this->say('⚠️ Unable to get stack info: ' . $e->getMessage());
        }

        try {
            // Get and display variables
            $variables = $this->getVariables();
            if ($variables !== '') {
                $this->displayVariables($variables);
            }
        } catch (Throwable $e) {
            $this->say('⚠️ Unable to get variables: ' . $e->getMessage());
        }
    }

    /**
     * Display stack information
     */
    private function displayStackInfo(string $xmlResponse): void
    {
        if ($xmlResponse === '') {
            return;
        }

        $xml = $this->parseXmlResponse($xmlResponse);
        if (! $xml instanceof SimpleXMLElement) {
            $this->say('⚠️ Failed to parse stack XML response');

            return;
        }

        $this->say('📍 Current execution position:');
        $top = null;
        foreach ($xml->stack ?? [] as $frame) {
            $level = (string) $frame['level'];
            $type = (string) $frame['type'];
            $filename = (string) $frame['filename'];
            $lineno = (string) $frame['lineno'];
            $where = (string) $frame['where'];
            $top ??= [$filename, (int) $lineno];

            // Extract just filename from path
            $shortFilename = basename($filename);
            $this->say("  📂 Level {$level}: {$where} at {$shortFilename}:{$lineno}");
        }

        if ($top === null) {
            return;
        }

        $this->followPane($top[0], $top[1]);
    }

    /**
     * Move the vim in the --follow-pane tmux pane to the stopped line.
     */
    private function followPane(string $fileUri, int $line): void
    {
        $pane = $this->options['followPane'] ?? null;
        if ($pane === null || ! str_starts_with($fileUri, 'file://')) {
            return;
        }

        $path = rawurldecode(substr($fileUri, 7));
        $vimPath = str_replace("'", "''", $path);
        $vimCommand = ":exe 'e +{$line} '.fnameescape('{$vimPath}')|match Visual /\\%{$line}l/";
        $tmux = proc_open(
            ['tmux', 'send-keys', '-t', $pane, 'Escape', ';', 'send-keys', '-t', $pane, '-l', $vimCommand, ';', 'send-keys', '-t', $pane, 'Enter'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        if ($tmux === false) {
            return;
        }

        proc_close($tmux);
    }

    /**
     * Display variables array with title (for step recording)
     *
     * @param array<string, string> $variables
     */
    private function displayVariableArray(array $variables, string $title): void
    {
        $this->say("📊 {$title}:");

        if ($variables === []) {
            $this->say('  (no variables)');

            return;
        }

        foreach ($variables as $name => $value) {
            if ($value === '[DELETED]') {
                $this->say("  🗑️  {$name} = [DELETED]");
            } else {
                $this->say("  📌 {$name} = {$value}");
            }
        }

        $this->say('');
    }

    /**
     * Display variables in readable format (from XML response)
     */
    private function displayVariables(string $xmlResponse): void
    {
        if ($xmlResponse === '') {
            return;
        }

        $xml = $this->parseXmlResponse($xmlResponse);
        if (! $xml instanceof SimpleXMLElement) {
            $this->say('⚠️ Failed to parse variables XML response');

            return;
        }

        $this->say('📊 Variables at current position:');

        // Handle both direct properties and nested in context element
        $properties = $xml->context->property ?? $xml->property ?? [];

        foreach ($properties as $property) {
            $name = (string) $property['name'];
            $type = (string) $property['type'];
            $encoding = (string) ($property['encoding'] ?? '');
            $rawValue = (string) $property;

            // Decode base64 if needed
            $value = $encoding === 'base64' ? base64_decode($rawValue) : $rawValue;

            // Handle arrays and objects
            if ($type === 'array' || $type === 'object') {
                $childCount = count($property->property ?? []);
                // Fix double $ issue - remove prefix if already present
                $displayName = str_starts_with($name, '$') ? $name : '$' . $name;
                $this->say("  📋 {$displayName} ({$type}[{$childCount}]): <expandable>");
            } else {
                // Format the value display based on type
                $displayValue = $this->formatVariableValue($value, $type);
                // Fix double $ issue - remove prefix if already present
                $displayName = str_starts_with($name, '$') ? $name : '$' . $name;
                $this->say("  📋 {$displayName} ({$type}): {$displayValue}");
            }
        }
    }

    /**
     * Format variable value for display
     */
    private function formatVariableValue(string $value, string $type): string
    {
        return match ($type) {
            'string' => '"' . $value . '"',
            'int', 'float' => $value,
            'bool' => $value === '1' ? 'true' : 'false',
            'null' => 'null',
            default => $value,
        };
    }

    /**
     * Parse XML response safely without error suppression
     */
    private function parseXmlResponse(string $xmlString): SimpleXMLElement|null
    {
        if ($xmlString === '') {
            return null;
        }

        // Save current libxml error handling state
        $useErrors = libxml_use_internal_errors(true);
        libxml_clear_errors();

        $xml = simplexml_load_string(DbgpXml::sanitize($xmlString));

        // Get any errors that occurred
        $errors = libxml_get_errors();

        // Clear errors for next time
        libxml_clear_errors();

        // Restore original error handling
        libxml_use_internal_errors($useErrors);

        if ($xml === false) {
            // Log XML parsing errors if any
            foreach ($errors as $error) {
                $this->log('XML Parse Error: ' . trim($error->message));
            }

            return null;
        }

        return $xml;
    }

    /**
     * Check if execution has completed
     */
    private function isExecutionComplete(string $response): bool
    {
        if ($response === '') {
            return true;  // Connection closed etc
        }

        // Check for DBGp response indicating completion (removed reason="ok")
        return str_contains($response, 'status="stopping"')
            || str_contains($response, 'status="stopped"');
    }

    /**
     * Read one DBGp frame ("length\0data\0").
     *
     * Reads whole chunks into a persistent buffer and slices frames out of it,
     * so the length header no longer costs one socket round-trip per digit. Any
     * bytes read past the current frame stay buffered for the next call. The
     * data body is taken by exact length (not by scanning for a NUL), so NUL
     * bytes inside the payload — e.g. anonymous-class names on PHP 8.3+ — are
     * preserved. The buffer belongs to the single Xdebug socket this server
     * owns and is reset when that socket is (re)accepted.
     */
    private function readDbgpFrame(Socket $socket): string
    {
        $timeoutValue = $this->options['readTimeout'] ?? self::DEFAULT_STEP_TIMEOUT;
        // If timeout is 0, don't use timeout cancellation (wait indefinitely)
        $timeout = $timeoutValue > 0 ? new TimeoutCancellation($timeoutValue) : null;

        try {
            // Length header: everything up to the first NUL. The length is pure
            // ASCII digits, so the first NUL is always the header delimiter.
            $nulPos = $this->fillDbgpBufferUntilNul($socket, $timeout);
            $length = (int) substr($this->dbgpReadBuffer, 0, $nulPos);

            if ($length <= 0) {
                throw new RuntimeException("Invalid response length: {$length}");
            }

            // Do NOT consume the header until the whole frame (header + NUL +
            // payload + trailing NUL) is buffered. If the payload read fails
            // partway (readTimeout fires, or the connection drops), the buffer
            // must still look like an intact, resumable frame — otherwise the
            // next read would misparse leftover payload bytes as a new length
            // header and desync every subsequent frame on this socket.
            $headerLength = $nulPos + 1;
            $frameLength = $headerLength + $length + 1;
            $this->fillDbgpBufferTo($socket, $timeout, $frameLength);

            $response = substr($this->dbgpReadBuffer, $headerLength, $length);
            $trailingNull = $this->dbgpReadBuffer[$headerLength + $length];
            $this->dbgpReadBuffer = substr($this->dbgpReadBuffer, $frameLength);

            if ($trailingNull !== "\0") {
                $this->log('Warning: Expected trailing NULL byte, got: ' . bin2hex($trailingNull));
            }

            return $response;
        } catch (Throwable $e) {
            throw new DebugSessionException('Failed to read DBGp frame: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Read chunks into the buffer until it contains a NUL; return its offset.
     */
    private function fillDbgpBufferUntilNul(Socket $socket, TimeoutCancellation|null $timeout): int
    {
        while (true) {
            $pos = strpos($this->dbgpReadBuffer, "\0");
            if ($pos !== false) {
                return $pos;
            }

            $this->dbgpReadBuffer .= $this->readDbgpChunk($socket, $timeout);
        }
    }

    /**
     * Read chunks into the buffer until it holds at least $need bytes.
     */
    private function fillDbgpBufferTo(Socket $socket, TimeoutCancellation|null $timeout, int $need): void
    {
        while (strlen($this->dbgpReadBuffer) < $need) {
            $this->dbgpReadBuffer .= $this->readDbgpChunk($socket, $timeout);
        }
    }

    private function readDbgpChunk(Socket $socket, TimeoutCancellation|null $timeout): string
    {
        $chunk = $timeout instanceof TimeoutCancellation ? $socket->read($timeout) : $socket->read();
        if ($chunk === null || $chunk === '') {
            throw new RuntimeException('Connection closed while reading DBGp frame');
        }

        return $chunk;
    }

    /**
     * Diagnostic message, shown only when XDEBUG_DEBUG is set
     */
    private function log(string $message): void
    {
        if ($this->jsonMode || ! getenv('XDEBUG_DEBUG')) {
            return;
        }

        $timestamp = date('H:i:s');
        echo "[{$timestamp}] {$message}\n";
    }

    /**
     * Output for the person at the REPL
     */
    private function say(string $message): void
    {
        if ($this->jsonMode || ($this->options['jsonOutput'] ?? false)) {
            return;
        }

        echo "{$message}\n";
    }

    /**
     * Best-effort, warning-only diagnostic for why binding our port failed.
     *
     * Invoked lazily — only after a real bind failure — instead of on every
     * construction. Shells out to `lsof`, which may be missing (containers,
     * Windows); any failure to obtain PIDs is silently treated as "unknown"
     * and never escalated, so this can never turn a bind failure into a
     * different error.
     */
    private function logExistingSessions(): void
    {
        $pidList = self::findPidsListeningOnPort($this->debugPort);
        if ($pidList === []) {
            return;
        }

        $this->log(sprintf('🔌 Port %d shared with other sessions: %s', $this->debugPort, implode(', ', $pidList)));
        $this->log('🎯 Using session key "xdebug-mcp" for isolation');
        $this->log('💡 IDEs can use different session keys (PHPSTORM, vscode, etc.)');
    }

    /**
     * Shell out to `lsof` to list PIDs bound to a port.
     *
     * @return list<string>
     */
    private static function findPidsListeningOnPort(int $port): array
    {
        $pids = shell_exec(sprintf('lsof -ti :%d 2>/dev/null', $port));

        return self::parsePidList($pids);
    }

    /**
     * Extracted for unit testing without shelling out to `lsof`. Returns an
     * empty list whenever the output is unavailable, errors, or finds nothing.
     *
     * @return list<string>
     */
    private static function parsePidList(string|false|null $lsofOutput): array
    {
        if (! $lsofOutput) {
            return [];
        }

        return array_values(array_filter(explode("\n", trim($lsofOutput))));
    }

    /**
     * Graceful exit with proper cleanup
     */
    private function gracefulExit(int $code = 0): void
    {
        $this->log('🏁 Gracefully exiting with proper cleanup...');

        // Close Xdebug connection if active
        if ($this->xdebugSocket && ! $this->xdebugSocket->isClosed()) {
            $this->xdebugSocket->close();
        }

        // Perform emergency cleanup to ensure resources are freed
        $this->emergencyCleanup();

        // Exit with specified code
        exit($code);
    }

    /**
     * Emergency cleanup called by register_shutdown_function
     * This ensures cleanup even on abnormal termination
     */
    public function emergencyCleanup(): void
    {
        static $alreadyCalled = false;

        // Prevent multiple calls
        if ($alreadyCalled) {
            return;
        }

        $alreadyCalled = true;

        $this->log('🚨 Emergency cleanup triggered');
        $this->cleanup();

        // Kill only the child process WE spawned, by its PID. The previous
        // `pkill -f "XDEBUG_SESSION=xdebug-mcp"` matched by command line and so
        // also killed the children of any OTHER concurrent xdebug-mcp session
        // (the session key is a constant, not per-session). kill() is a no-op
        // if the process has already exited.
        if (! ($this->process instanceof Process)) {
            return;
        }

        try {
            $this->process->kill();
        } catch (Throwable) {
            // Already exited / nothing to kill.
        }
    }

    /**
     * Cleanup resources
     */
    private function cleanup(): void
    {
        // Close server socket if still open
        if ($this->server instanceof ServerSocket) {
            try {
                $this->server->close();
            } catch (Throwable) {
                // Ignore cleanup errors
            }
        }

        // Close Xdebug connection
        if ($this->xdebugSocket && ! $this->xdebugSocket->isClosed()) {
            try {
                // Only send detach if connection is still writable
                if ($this->xdebugSocket->isWritable()) {
                    $this->sendCommand('detach');
                }
            } catch (Throwable) {
                // Ignore cleanup errors - connection may already be broken
            }

            $this->xdebugSocket->close();
        }

        // Output Step Recording results in JSON mode (always output even if no
        // breaks hit). A target that never launched — e.g. Xdebug could not be
        // resolved for it — has no run to describe, and an empty document would
        // read as a successful run that simply hit nothing.
        if ($this->jsonMode && $this->targetLaunched) {
            $this->outputStepRecordingResults();
        }

        $this->log('🧹 Cleanup completed');
    }

    /**
     * Encode xstep JSON output with user-selected formatting.
     *
     * @param XstepJsonOutput $result
     */
    private function encodeJsonOutput(array $result): string
    {
        $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
        $pretty = ($this->options['pretty'] ?? false) === true;
        if ($pretty) {
            $flags |= JSON_PRETTY_PRINT;
        }

        // An empty variables map still has to encode as a JSON object
        $breaks = array_map(
            static fn (array $break): array => ($break['variables'] ?? null) === []
                ? array_replace($break, ['variables' => new stdClass()])
                : $break,
            $result['breaks'],
        );
        $json = json_encode(array_replace($result, ['breaks' => $breaks]), $flags);
        if (! $pretty) {
            return $json;
        }

        return preg_replace_callback(
            '/^( +)/m',
            static fn (array $matches): string => str_repeat(' ', (int) (strlen($matches[1]) / 2)),
            $json,
        ) ?? $json;
    }

    /**
     * An `onResult` sink receives the document instead of stdout. The process
     * exits right after the document is produced, so this is the only way for
     * an embedding script (bin/xback) to reshape it.
     *
     * @param XstepJsonOutput $result
     */
    private function emitResult(array $result): void
    {
        $sink = $this->options['onResult'] ?? null;
        if ($sink !== null) {
            $sink($result);

            return;
        }

        echo $this->encodeJsonOutput($result) . "\n";
    }

    /**
     * Add the actually-bound debug port to the JSON result, so a caller only
     * seeing --json output can still tell which port Xdebug is listening on.
     *
     * `requested_port` is only included when it differs from `debug_port` —
     * i.e. when startXdebugListener() fell back to an ephemeral port because
     * the configured one was already in use (see listenOnAvailablePort()).
     *
     * @param XstepJsonOutput $result
     *
     * @return XstepJsonOutput
     */
    private function addPortInfoToResult(array $result): array
    {
        $result['debug_port'] = $this->effectiveDebugPort;
        if ($this->effectiveDebugPort !== $this->debugPort) {
            $result['requested_port'] = $this->debugPort;
        }

        return $result;
    }

    private function getMaxValueBytes(): int|null
    {
        $maxValueBytes = $this->options['maxValueBytes'] ?? null;

        return is_int($maxValueBytes) && $maxValueBytes > 0 ? $maxValueBytes : null;
    }

    /**
     * @param array<string, string> $variables
     *
     * @return array<string, string>
     */
    private function selectRecordedVariables(array $variables): array
    {
        $vars = $this->options['vars'] ?? null;
        if (is_array($vars)) {
            return array_intersect_key($variables, array_flip($vars));
        }

        return array_diff_key($variables, self::COMPOSER_GLOBALS);
    }

    private function getMaxDepth(): int|null
    {
        $maxDepth = $this->options['maxDepth'] ?? null;

        return is_int($maxDepth) && $maxDepth > 0 ? $maxDepth : null;
    }

    /**
     * Number of stack frames to capture at a breakpoint. Defaults to
     * STACK_CONTEXT_LIMIT for xstep's interactive display; callers that need
     * a caller-controlled depth (e.g. bin/xback's `--depth`) pass `stackFrames`
     * so the frames aren't truncated before the caller's own slicing runs.
     */
    private function getStackFrameLimit(): int
    {
        $stackFrames = $this->options['stackFrames'] ?? null;

        return is_int($stackFrames) && $stackFrames > 0 ? $stackFrames : self::STACK_CONTEXT_LIMIT;
    }

    private function truncateStringValue(string $value, int|null $maxBytes): string
    {
        if ($maxBytes === null || strlen($value) <= $maxBytes) {
            return $value;
        }

        return mb_strcut($value, 0, $maxBytes, 'UTF-8') . "... (truncated, {$maxBytes} bytes)";
    }

    private function truncateVariableDisplay(string $value, int|null $maxBytes = null): string
    {
        return $this->truncateStringValue($value, $maxBytes ?? $this->getMaxValueBytes());
    }

    /**
     * Output Step Recording results in JSON format
     */
    private function outputStepRecordingResults(): void
    {
        if ($this->stepRecordingOutputDone) {
            return;
        }

        $this->stepRecordingOutputDone = true;

        $result = ['$schema' => 'https://koriym.github.io/xdebug-mcp/schemas/xstep.json'];

        if ($this->recordedBreakpoint !== null) {
            $result['breakpoint'] = $this->recordedBreakpoint;
        }

        $result['breaks'] = $this->breaks;

        // Preserve caller-provided context in JSON output
        if (($this->options['context'] ?? '') !== '') {
            $result['context'] = $this->options['context'];
        }

        // Add trace file if available - use the most recent trace file directly
        try {
            // Get all trace files sorted by modification time
            $allTraceFiles = array_merge(
                glob('/tmp/trace*.xt') ?: [],
                glob('/var/tmp/trace*.xt') ?: [],
                glob('/tmp/trace*.xt.gz') ?: [],
                glob('/var/tmp/trace*.xt.gz') ?: [],
            );

            // Debug: Add trace file search info to output
            if ($this->jsonMode && getenv('XDEBUG_DEBUG')) {
                $result['debug'] = [
                    'trace_files_found' => count($allTraceFiles),
                    'search_patterns' => ['/tmp/trace*.xt', '/var/tmp/trace*.xt', '/tmp/trace*.xt.gz', '/var/tmp/trace*.xt.gz'],
                    'latest_file' => $allTraceFiles !== [] ? $allTraceFiles[0] : null,
                ];
            }

            if ($allTraceFiles !== []) {
                // Sort by modification time (newest first)
                usort($allTraceFiles, static fn ($a, $b): int => filemtime($b) - filemtime($a));
                $latestTraceFile = $allTraceFiles[0];

                // Use XdebugTracer for comprehensive trace statistics
                $tracer = new XdebugTracer();
                $result['trace'] = $tracer->generateTraceStatistics($latestTraceFile);
            } else {
                // No trace files found - use token-optimized structure
                $result['trace'] = [
                    'file' => '',
                    'lines' => 0,
                    'functions' => 0,
                    'max_depth' => 0,
                    'db_queries' => 0,
                ];
            }
        } catch (Throwable $e) {
            // Error handling - still provide trace structure with error
            $result['trace'] = [
                'file' => '',
                'lines' => 0,
                'functions' => 0,
                'max_depth' => 0,
                'db_queries' => 0,
                'error' => $e->getMessage(),
            ];
        }

        $this->emitResult($this->addPortInfoToResult($result));
    }

    /**
     * Handle Claude analysis command
     */
    private function handleClaudeCommand(string $args): void
    {
        $this->log('🤖 Analyzing execution trace with Claude...');

        try {
            // Get current breakpoint context
            $context = $this->getCurrentDebugContext();

            // Build analysis prompt
            $prompt = $this->buildClaudeAnalysisPrompt($context, $args);

            // Execute Claude analysis
            $claudeCommand = 'claude --print ' . escapeshellarg($prompt);
            $this->log('💭 Executing: ' . $claudeCommand);

            // Run Claude analysis in background and show output
            $output = shell_exec($claudeCommand . ' 2>&1');

            if ($output) {
                $this->say('📊 Claude Analysis Result:');
                $lines = explode("\n", trim($output));
                foreach ($lines as $line) {
                    if (in_array(trim($line), ['', '0'], true)) {
                        continue;
                    }

                    $this->say('   ' . $line);
                }
            } else {
                $this->say('❌ Claude analysis failed or produced no output');
            }
        } catch (Throwable $e) {
            $this->say('❌ Claude analysis error: ' . $e->getMessage());
        }
    }

    /**
     * Get current debug context for Claude analysis
     *
     * @return array{target_script: string, debug_port: int, trace_file: string|null, breakpoint_line: int|null, current_variables?: array<string, string>, current_stack?: list<string>}
     */
    private function getCurrentDebugContext(): array
    {
        $context = [
            'target_script' => $this->targetScript,
            'debug_port' => $this->effectiveDebugPort,
            'trace_file' => $this->traceFile,
            'breakpoint_line' => $this->initialBreakpointLine,
        ];

        // Try to get current variables if possible
        try {
            $variables = $this->getCurrentVariables();
            if ($variables !== []) {
                $context['current_variables'] = $variables;
            }
        } catch (Throwable) {
            // Variables not available, continue without them
        }

        // Try to get stack trace
        try {
            $stack = $this->getStackTrace();
            if ($stack !== []) {
                $context['current_stack'] = $stack;
            }
        } catch (Throwable) {
            // Stack not available, continue without it
        }

        return $context;
    }

    /**
     * Build Claude analysis prompt with context
     *
     * @param array<string, string|int|array<array-key, string>|null> $context
     */
    private function buildClaudeAnalysisPrompt(array $context, string $userArgs): string
    {
        $targetScriptValue = $context['target_script'] ?? '';
        $targetScript = is_string($targetScriptValue) ? basename($targetScriptValue) : '';

        $prompt = "Analyze PHP debugging session for {$targetScript}:\n\n";

        // Add trace file analysis
        $traceFile = $context['trace_file'] ?? '';
        if (is_string($traceFile) && $traceFile !== '' && file_exists($traceFile)) {
            $prompt .= "## Trace Analysis\n";
            $prompt .= "Please analyze the execution trace: {$traceFile}\n\n";

            // Include last 20 lines of trace for context
            $traceLines = file($traceFile);
            if ($traceLines !== false && $traceLines !== []) {
                $lastLines = array_slice($traceLines, -20);
                $prompt .= "Recent trace data:\n```\n" . implode('', $lastLines) . "```\n\n";
            }
        }

        // Add current variables if available
        $currentVariables = $context['current_variables'] ?? [];
        if (is_array($currentVariables) && $currentVariables !== []) {
            $prompt .= "## Current Variables\n";
            foreach ($currentVariables as $var => $value) {
                $prompt .= "- \${$var} = {$value}\n";
            }

            $prompt .= "\n";
        }

        // Add breakpoint context
        $breakpointLineValue = $context['breakpoint_line'] ?? '';
        if (is_scalar($breakpointLineValue) && $breakpointLineValue !== '' && $breakpointLineValue !== 0) {
            $prompt .= "## Breakpoint Context\n";
            $prompt .= "Stopped at line {$breakpointLineValue} in {$targetScript}\n\n";
        }

        // Add user-specific analysis request
        if ($userArgs !== '' && $userArgs !== '0') {
            $prompt .= "## Specific Analysis Request\n";
            $prompt .= $userArgs . "\n\n";
        }

        $prompt .= "## Analysis Focus\n";
        $prompt .= "Please provide:\n";
        $prompt .= "1. Call chain analysis leading to current breakpoint\n";
        $prompt .= "2. Variable state analysis and any anomalies\n";
        $prompt .= "3. Root cause identification if this is a bug investigation\n";
        $prompt .= "4. Performance insights from trace data\n";

        return $prompt . "5. Suggested next debugging steps or code fixes\n";
    }

    /**
     * Get current variables from debugger session
     *
     * @return array<string, string>
     */
    public function getCurrentVariables(): array
    {
        try {
            $response = $this->withRenderFeatures(fn (): string => $this->sendCommand('context_get', ['c' => '0']));

            if ($response === '' || $response === '0') {
                return [];
            }

            $variables = [];
            $useErrors = libxml_use_internal_errors(true);
            libxml_clear_errors();
            $xml = simplexml_load_string(DbgpXml::sanitize($response));
            libxml_clear_errors();
            libxml_use_internal_errors($useErrors);
            if ($xml && (property_exists($xml, 'property') && $xml->property !== null)) {
                foreach ($xml->property as $prop) {
                    $name = $this->decodeAttribute($prop, 'name');
                    $type = (string) $prop['type'];

                    if ($type === 'array' || $type === 'object') {
                        $numChildren = (int) ($prop['numchildren'] ?? 0);
                        $variables[$name] = "{$type}: " . $this->renderContainerJson($prop, $type, $numChildren);

                        continue;
                    }

                    $variables[$name] = $this->truncateVariableDisplay("{$type}: {$this->decodePropertyValue($prop)}");
                }
            }

            return $variables;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Runs DBGp commands under xstep's rendering depth and string length,
     * restoring the session's feature values so other commands see Xdebug's defaults.
     *
     * @param Closure(): string $send
     */
    private function withRenderFeatures(Closure $send): string
    {
        $features = ['max_depth' => (string) ($this->getMaxDepth() ?? self::DEFAULT_MAX_DEPTH)];
        $maxValueBytes = $this->getMaxValueBytes();
        if ($maxValueBytes !== null) {
            $features['max_data'] = (string) $maxValueBytes;
        }

        $restore = [];
        foreach ($features as $feature => $value) {
            if (! array_key_exists($feature, $this->sessionFeatures)) {
                $this->sessionFeatures[$feature] = $this->getFeature($feature);
            }

            $original = $this->sessionFeatures[$feature];
            if ($original === null || $original === $value) {
                continue;
            }

            $this->sendCommand('feature_set', ['n' => $feature, 'v' => $value]);
            $restore[$feature] = $original;
        }

        try {
            return $send();
        } finally {
            foreach ($restore as $feature => $value) {
                $this->sendCommand('feature_set', ['n' => $feature, 'v' => $value]);
            }
        }
    }

    private function getFeature(string $feature): string|null
    {
        $xml = $this->parseXmlResponse($this->sendCommand('feature_get', ['n' => $feature]));
        if ($xml === null || (string) ($xml['supported'] ?? '') !== '1') {
            return null;
        }

        $value = trim((string) $xml);

        return $value === '' ? null : $value;
    }

    private function renderContainerJson(SimpleXMLElement $prop, string $type, int $numChildren): string
    {
        $json = json_encode($this->renderProperty($prop), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            return $type === 'array'
                ? "[{$numChildren} items]"
                : (string) ($prop['classname'] ?? 'object') . " [{$numChildren} properties]";
        }

        // Make it more readable by adding spaces after colons and commas outside string literals
        $json = (string) preg_replace('/"(?:[^"\\\\]|\\\\.)*"(*SKIP)(*FAIL)|([,:])\s*/', '$1 ', $json);

        return $this->truncateStringValue($json, $this->getMaxValueBytes() ?? self::DEFAULT_MAX_VALUE_BYTES);
    }

    /**
     * Private properties declared by a parent class arrive named `*Class*name`;
     * a private one sharing its name with another property, or one named `__class`, is keyed `Class::name`.
     * Xdebug marks array recursion only, so an object cycle repeats down to the depth limit.
     */
    private function renderProperty(SimpleXMLElement $prop): mixed
    {
        $type = (string) $prop['type'];
        if ($type !== 'array' && $type !== 'object') {
            return match ($type) {
                'int' => (int) (string) $prop,
                'float' => is_numeric((string) $prop) ? (float) (string) $prop : (string) $prop,
                'bool' => (string) $prop === '1',
                'null' => null,
                'string' => $this->decodePropertyValue($prop),
                default => trim("{$type} {$this->decodePropertyValue($prop)}"),
            };
        }

        $className = isset($prop['classname']) ? $this->decodeAttribute($prop, 'classname') : 'object';
        $label = $type === 'array' ? 'array' : "object:{$className}";
        if ((string) ($prop['recursive'] ?? '') === '1') {
            return "[RECURSION {$label}]";
        }

        $numChildren = (int) ($prop['numchildren'] ?? 0);
        $children = [];
        foreach ($prop->property ?? [] as $child) {
            $children[] = $child;
        }

        if ($numChildren > 0 && $children === []) {
            return $type === 'array' ? "[MAX_DEPTH array({$numChildren})]" : "[MAX_DEPTH object:{$className}]";
        }

        $out = $type === 'object' ? ['__class' => $className] : [];
        $named = [];
        $nameCount = [];
        foreach ($children as $child) {
            $owner = null;
            $name = $this->decodeAttribute($child, 'name');
            $isPrivate = str_contains((string) $child['facet'], 'private');
            if ($isPrivate && $type === 'object' && preg_match('/^\*([^*]+)\*(.+)$/s', $name, $matches) === 1) {
                [, $owner, $name] = $matches;
            }

            $named[] = [$owner, $name, $child, $isPrivate];
            $nameCount[$name] = ($nameCount[$name] ?? 0) + 1;
        }

        $isList = $type === 'array';
        foreach ($named as $index => [$owner, $name, $child, $isPrivate]) {
            if ($isPrivate && $type === 'object' && $nameCount[$name] > 1) {
                $name = ($owner ?? $className) . "::{$name}";
            } elseif ($type === 'object' && $name === '__class') {
                $name = ($owner ?? $className) . '::__class';
            }

            $isList = $isList && $name === (string) $index;
            $out[$name] = $this->renderProperty($child);
        }

        if ($numChildren > count($children)) {
            if ($isList) {
                $out[] = "... ({$numChildren} total)";
            } else {
                $out['...'] = "({$numChildren} total)";
            }
        }

        return $out;
    }

    /**
     * Xdebug declares its XML ISO-8859-1 but writes names as raw UTF-8 bytes, so libxml widens each byte;
     * this narrows them back.
     */
    private function decodeAttribute(SimpleXMLElement $prop, string $attribute): string
    {
        return $this->toValidUtf8(preg_replace_callback(
            '/[\xC2\xC3][\x80-\xBF]/',
            static fn (array $m): string => chr(((ord($m[0][0]) & 0x1F) << 6) | (ord($m[0][1]) & 0x3F)),
            (string) $prop[$attribute],
        ) ?? (string) $prop[$attribute]);
    }

    /** A string cut by Xdebug's max_data loses its partial last character and gains a truncation note. */
    private function decodePropertyValue(SimpleXMLElement $prop): string
    {
        $value = (string) $prop;
        if ((string) ($prop['encoding'] ?? '') === 'base64') {
            $value = base64_decode($value);
        }

        $bytes = strlen($value);
        if ((string) $prop['type'] !== 'string' || (int) ($prop['size'] ?? $bytes) <= $bytes) {
            return $this->toValidUtf8($value);
        }

        $value = (string) preg_replace('/(?:[\xC0-\xDF]|[\xE0-\xEF][\x80-\xBF]?|[\xF0-\xF7][\x80-\xBF]{0,2})$/', '', $value);

        return "{$this->toValidUtf8($value)}... (truncated, {$bytes} bytes)";
    }

    /** Recorded values end up in JSON output, which rejects invalid UTF-8; such bytes become U+FFFD. */
    private function toValidUtf8(string $value): string
    {
        if (preg_match('//u', $value) === 1) {
            return $value;
        }

        $decoded = json_decode(json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR);

        return is_string($decoded) ? $decoded : '';
    }

    /**
     * @param array<string, string> $previousVariables
     * @param array<string, string> $currentVariables
     *
     * @return VariableDiff
     */
    private function buildVariableDiff(array $previousVariables, array $currentVariables): array
    {
        $diff = [];
        foreach ($currentVariables as $name => $after) {
            if (! array_key_exists($name, $previousVariables)) {
                $diff[$name] = $this->createVariableDiffEntry('added', null, $after);

                continue;
            }

            $before = $previousVariables[$name];
            if ($before === $after) {
                continue;
            }

            $diff[$name] = $this->createVariableDiffEntry('changed', $before, $after);
        }

        foreach ($previousVariables as $name => $before) {
            if (array_key_exists($name, $currentVariables)) {
                continue;
            }

            $diff[$name] = $this->createVariableDiffEntry('removed', $before, null);
        }

        return $diff;
    }

    /** @return VariableDiffEntry */
    private function createVariableDiffEntry(string $change, string|null $before, string|null $after): array
    {
        $display = $after ?? $before ?? '';
        $parsed = $this->parseVariableDisplay($display);
        $entry = [
            'change' => $change,
            'type' => $parsed['type'],
        ];

        if ($before !== null) {
            $entry['before'] = $before;
        }

        if ($after !== null) {
            $entry['after'] = $after;
        }

        if ($before !== null && $after !== null) {
            $keyDiff = $this->buildShallowKeyDiff($before, $after);
            if ($keyDiff !== null) {
                $entry['keys'] = $keyDiff;
            }
        }

        return $entry;
    }

    /** @return array{type: string, value: mixed, structured: bool} */
    private function parseVariableDisplay(string $display): array
    {
        if (preg_match('/^(array|object):\s*(.*)$/s', $display, $matches) === 1) {
            try {
                $value = json_decode($matches[2], true, 512, JSON_THROW_ON_ERROR);
                if (is_array($value)) {
                    return [
                        'type' => $matches[1],
                        'value' => $value,
                        'structured' => true,
                    ];
                }
            } catch (Throwable) {
                // Fall through to scalar-style diff when compact rendering is not JSON.
            }

            return [
                'type' => $matches[1],
                'value' => $display,
                'structured' => false,
            ];
        }

        if (preg_match('/^([a-zA-Z_][a-zA-Z0-9_]*):/', $display, $matches) === 1) {
            return [
                'type' => $matches[1],
                'value' => $display,
                'structured' => false,
            ];
        }

        return [
            'type' => 'scalar',
            'value' => $display,
            'structured' => false,
        ];
    }

    /** @return array{added: array<string, string>, removed: array<string, string>, changed: array<string, array{before: string, after: string}>}|null */
    private function buildShallowKeyDiff(string $before, string $after): array|null
    {
        $beforeParsed = $this->parseVariableDisplay($before);
        $afterParsed = $this->parseVariableDisplay($after);
        if (! $beforeParsed['structured'] || ! $afterParsed['structured']) {
            return null;
        }

        if ($beforeParsed['type'] !== $afterParsed['type'] || ! is_array($beforeParsed['value']) || ! is_array($afterParsed['value'])) {
            return null;
        }

        $beforeMap = $this->buildShallowValueMap($this->normalizeShallowValueMap($beforeParsed['value']));
        $afterMap = $this->buildShallowValueMap($this->normalizeShallowValueMap($afterParsed['value']));
        $added = [];
        $removed = [];
        $changed = [];

        foreach ($afterMap as $key => $value) {
            if (! array_key_exists($key, $beforeMap)) {
                $added[$key] = $value;

                continue;
            }

            if ($beforeMap[$key] === $value) {
                continue;
            }

            $changed[$key] = [
                'before' => $beforeMap[$key],
                'after' => $value,
            ];
        }

        foreach ($beforeMap as $key => $value) {
            if (array_key_exists($key, $afterMap)) {
                continue;
            }

            $removed[$key] = $value;
        }

        if ($added === [] && $removed === [] && $changed === []) {
            return null;
        }

        return [
            'added' => $added,
            'removed' => $removed,
            'changed' => $changed,
        ];
    }

    /**
     * @param ShallowJsonMap $value
     *
     * @return array<string, string>
     */
    private function buildShallowValueMap(array $value): array
    {
        $map = [];
        foreach ($value as $key => $item) {
            $map[(string) $key] = $this->stringifyShallowValue($item);
        }

        return $map;
    }

    /** @return ShallowJsonMap */
    private function normalizeShallowValueMap(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $normalized = [];
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $normalized[$key] = $this->normalizeShallowChildMap($item);

                continue;
            }

            $normalized[$key] = is_scalar($item) || $item === null ? $item : $this->stringifyShallowValue($item);
        }

        return $normalized;
    }

    /** @return array<array-key, string|int|float|bool|null> */
    private function normalizeShallowChildMap(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $normalized = [];
        foreach ($value as $key => $item) {
            $normalized[$key] = is_scalar($item) || $item === null ? $item : $this->stringifyShallowValue($item);
        }

        return $normalized;
    }

    private function stringifyShallowValue(mixed $value): string
    {
        if (is_array($value)) {
            return 'array(' . count($value) . ')';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if ($value === null) {
            return 'null';
        }

        if (is_scalar($value)) {
            return $this->truncateVariableDisplay((string) $value);
        }

        return 'unknown';
    }

    /**
     * Get current stack trace
     *
     * @return list<string>
     */
    private function getStackTrace(): array
    {
        try {
            $response = $this->sendCommand('stack_get');

            if ($response === '' || $response === '0') {
                return [];
            }

            $stack = [];
            foreach ($this->parseStackFrames($response) as $frame) {
                $stack[] = "{$frame['function']} at {$frame['file']}:{$frame['line']}";
            }

            return $stack;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Get trace file information (token-optimized)
     *
     * @return array{file: string, lines: int, functions: int, max_depth: int, db_queries: int}
     */
    private function getTraceInfo(): array
    {
        // Look for trace files with various patterns
        $patterns = [
            '/tmp/trace.*.xt',
            '/tmp/trace-*-' . basename($this->targetScript, '.php') . '.xt',
            '/tmp/trace-*.xt',
        ];

        $allTraceFiles = [];
        foreach ($patterns as $pattern) {
            $files = glob($pattern);
            if (! $files) {
                continue;
            }

            array_push($allTraceFiles, ...$files);
        }

        if ($allTraceFiles === []) {
            return [
                'file' => '',
                'lines' => 0,
                'functions' => 0,
                'max_depth' => 0,
                'db_queries' => 0,
            ];
        }

        // Remove duplicates and sort by modification time, get the most recent
        $allTraceFiles = array_unique($allTraceFiles);
        usort($allTraceFiles, static fn ($a, $b): int => filemtime($b) - filemtime($a));

        $latestTrace = $allTraceFiles[0];

        // Use XdebugTracer for token-optimized statistics
        $tracer = new XdebugTracer();

        return $tracer->generateTraceStatistics($latestTrace);
    }

    /**
     * Process multiple breakpoints with safety limits
     */
    private function processMultipleBreakpoints(): void
    {
        $this->log('📊 exit-on-break mode: processing breakpoints...');
        $breaks = [];
        $maxBreaks = 20; // Safety limit
        $executionStartTime = microtime(true);
        $maxExecutionTime = 30.0; // 30 seconds
        $lastLocation = null;
        $sameLocationCount = 0;
        $breakCount = 0;
        /** @var array<string, string>|null $previousVariables */
        $previousVariables = null;

        try {
            // Start execution
            $response = $this->sendCommand('run');

            while (! $this->isExecutionComplete($response) && $breakCount < $maxBreaks) {
                // Check execution time limit
                if (microtime(true) - $executionStartTime > $maxExecutionTime) {
                    $this->log('⚠️ Execution time limit reached (30s)');
                    break;
                }

                if ($this->didBreak($response)) {
                    $breakCount++;
                    $this->log("🎯 Breakpoint #{$breakCount} hit");

                    // Get current location from break response
                    $this->log('📋 Break response: ' . substr($response, 0, 200) . '...');
                    $currentLocation = $this->extractLocationFromBreakResponse($response);
                    $currentLocationData = $this->extractLocationDataFromBreakResponse($response);
                    $this->activeBreakpoint = $currentLocationData !== null
                        ? $this->resolveBreakpointForLocation($currentLocationData)
                        : null;

                    // Check for infinite loop (same location repeatedly)
                    if ($currentLocation === $lastLocation) {
                        $sameLocationCount++;
                        if ($sameLocationCount >= 3) {
                            $this->log('⚠️ Infinite loop detected (same location hit 3 times)');
                            break;
                        }
                    } else {
                        $sameLocationCount = 1;
                        $lastLocation = $currentLocation;
                    }

                    $this->log("📍 Current location: $currentLocation");

                    // Capture debug state at breakpoint (before step)
                    $debugState = $this->captureCurrentDebugState($breakCount, $this->activeBreakpoint);
                    if ($debugState !== null) {
                        if ($previousVariables !== null) {
                            $diff = $this->buildVariableDiff($previousVariables, $debugState['variables']);
                            if ($diff !== []) {
                                $debugState['diff'] = $diff;
                            }
                        }

                        $previousVariables = $debugState['variables'];
                        $breaks[] = $debugState;
                        $this->log("✅ Debug state captured for step $breakCount");
                    } else {
                        $this->log("❌ Failed to capture debug state for step $breakCount");
                    }

                    // Continue to next breakpoint
                    $response = $this->sendCommand('run');
                } else {
                    // Unexpected state, continue
                    $response = $this->sendCommand('run');
                }
            }

            if ($breakCount >= $maxBreaks) {
                $this->log("⚠️ Maximum breakpoints limit reached ({$maxBreaks})");
            }
        } catch (Throwable $e) {
            $this->log('❌ Error during breakpoint processing: ' . $e->getMessage());
        }

        // Output final result
        $this->outputMultipleBreakResults($breaks);
    }

    /**
     * Capture current debug state for a breakpoint
     *
     * @param array{id: string, label: string, file: string, line: int, condition?: string}|null $breakpoint
     *
     * @return array{step: int, stack: list<array{function: string, file: string, line: int}>, breakpoint: array{id: string, label: string}, variables: array<string, string>}|null
     */
    private function captureCurrentDebugState(int $breakNumber, array|null $breakpoint = null): array|null
    {
        try {
            $stackXml = $this->getStack();
            $this->log('📋 Stack info: ' . json_encode($stackXml, JSON_THROW_ON_ERROR));

            $variables = $this->selectRecordedVariables($this->getCurrentVariables());
            $this->log('📋 Variables: ' . json_encode($variables, JSON_THROW_ON_ERROR));

            // Parse stack XML to get current location
            $stackFrames = $this->parseStackFrames($stackXml);
            $topFrame = $stackFrames[0] ?? [
                'function' => '{main}',
                'file' => basename($this->targetScript),
                'line' => 1,
            ];
            $location = [
                'file' => $topFrame['file'],
                'line' => $topFrame['line'],
            ];

            // Keep the fallback frame in `stack` when XML parsing yields no frames,
            // so the machine-readable file/line is never lost (stack[0] is the contract).
            $stack = $stackFrames !== []
                ? array_slice($stackFrames, 0, $this->getStackFrameLimit())
                : [$topFrame];

            return [
                'step' => $breakNumber,
                'stack' => $stack,
                'breakpoint' => $breakpoint !== null
                    ? ['id' => $breakpoint['id'], 'label' => $breakpoint['label']]
                    : $this->breakpointReferenceForLocation($location),
                'variables' => $variables,
            ];
        } catch (Throwable $e) {
            $this->log('❌ Error in captureCurrentDebugState: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * Parse stack XML response into compact frame data.
     *
     * @return list<array{function: string, file: string, line: int}>
     */
    private function parseStackFrames(string $stackXml): array
    {
        try {
            $useErrors = libxml_use_internal_errors(true);
            libxml_clear_errors();
            $xml = simplexml_load_string(DbgpXml::sanitize($stackXml));
            libxml_clear_errors();
            libxml_use_internal_errors($useErrors);
            if (! $xml || (! property_exists($xml, 'stack') || $xml->stack === null)) {
                return [];
            }

            $frames = [];
            foreach ($xml->stack as $frame) {
                $filename = (string) ($frame['filename'] ?? '');
                $file = str_replace('file://', '', $filename);
                $function = (string) ($frame['where'] ?? '');
                $frames[] = [
                    'function' => $function !== '' ? $function : '{main}',
                    'file' => $file !== '' ? basename($file) : basename($this->targetScript),
                    'line' => (int) ($frame['lineno'] ?? 0),
                ];
            }

            return $frames;
        } catch (Throwable $e) {
            $this->log('❌ Error parsing stack frames: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * Output results for multiple breakpoints
     *
     * @param list<DebugBreak> $breaks
     */
    private function outputMultipleBreakResults(array $breaks): void
    {
        $debugState = [
            '$schema' => 'https://koriym.github.io/xdebug-mcp/schemas/xstep.json',
            'breaks' => $breaks,
            'trace' => $this->getTraceInfo(),
        ];

        // Add context if provided
        if (isset($this->options['context']) && $this->options['context'] !== '') {
            $debugState['context'] = $this->options['context'];
        }

        // Output format based on jsonMode or jsonOutput option
        if ($this->jsonMode || ($this->options['jsonOutput'] ?? false)) {
            $this->emitResult($this->addPortInfoToResult($debugState));

            // Mark step-recording output as done only after JSON was successfully
            // emitted so the cleanup phase can still fall back to its own output
            // if encoding throws. See issue #67.
            $this->stepRecordingOutputDone = true;
        } else {
            // Human-readable format
            $this->say("\n" . str_repeat('=', 60));
            $this->say('🎯 MULTIPLE BREAKPOINTS DEBUG RESULT');
            $this->say(str_repeat('=', 60));

            foreach ($breaks as $break) {
                $frame = $break['stack'][0] ?? ['file' => '', 'line' => 0];
                $this->say("📍 Step {$break['step']}: {$frame['file']}:{$frame['line']}");

                $variables = $break['variables'] ?? [];
                if ($variables !== []) {
                    $this->say('📊 Variables:');
                    foreach ($variables as $name => $value) {
                        $this->say("  {$name} = {$value}");
                    }
                }

                $this->say('');
            }

            if ($debugState['trace']['file'] !== '') {
                $this->say("📈 Trace file: {$debugState['trace']['file']}");
                $this->say("📊 Trace lines: {$debugState['trace']['lines']}");
            }
        }
    }

    /**
     * Extract location information from break response
     */
    private function extractLocationFromBreakResponse(string $response): string
    {
        $location = $this->extractLocationDataFromBreakResponse($response);
        if ($location !== null) {
            return "{$location['file']}:{$location['line']}";
        }

        return 'unknown:0';
    }

    /**
     * Extract structured location information from break response.
     *
     * @return array{file: string, line: int}|null
     */
    private function extractLocationDataFromBreakResponse(string $response): array|null
    {
        try {
            $useErrors = libxml_use_internal_errors(true);
            libxml_clear_errors();
            $xml = simplexml_load_string(DbgpXml::sanitize($response));
            libxml_clear_errors();
            libxml_use_internal_errors($useErrors);
            if ($xml) {
                // Register xdebug namespace
                $xml->registerXPathNamespace('xdebug', 'https://xdebug.org/dbgp/xdebug');
                $messages = $xml->xpath('//xdebug:message');

                if (is_array($messages) && $messages !== []) {
                    $message = $messages[0];
                    $filename = (string) $message['filename'];
                    $lineno = (string) $message['lineno'];
                    // Remove file:// prefix if present
                    $filename = str_replace('file://', '', $filename);

                    return [
                        'file' => basename($filename),
                        'line' => (int) $lineno,
                    ];
                }
            }
        } catch (Throwable $e) {
            $this->log('❌ Error parsing break response: ' . $e->getMessage());
        }

        return null;
    }

    /**
     * Get current debugging location (file:line)
     */
    public function getCurrentLocation(): string
    {
        try {
            if (! $this->isConnected()) {
                return 'not_connected:0';
            }

            // Send status command to get current location
            $response = $this->sendCommand('status -i ' . $this->getNextTransactionId());

            return $this->extractLocationFromBreakResponse($response);
        } catch (Throwable $e) {
            $this->log('❌ Error getting current location: ' . $e->getMessage());

            return 'error:0';
        }
    }

    /**
     * Storage for backtrace results
     *
     * @var list<string>
     */
    private array $backtraceResult = [];

    /**
     * Get backtrace result by using existing getStackTrace method
     *
     * @return list<string>
     */
    public function getBacktraceResult(): array
    {
        try {
            $this->backtraceResult = $this->getStackTrace();

            return $this->backtraceResult;
        } catch (Throwable $e) {
            $this->log('❌ Error getting backtrace: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * Set the should exit flag for clean shutdown
     */
    public function setShouldExit(bool $exit): void
    {
        $this->shouldExit = $exit;
    }
}
