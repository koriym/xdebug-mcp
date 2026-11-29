<?php

declare(strict_types=1);

namespace Koriym\XdebugMcp\Profiler;

use Generator;
use HashContext;
use Koriym\XdebugMcp\Utilities\VendorFilter;
use RuntimeException;

use function array_filter;
use function array_key_last;
use function array_keys;
use function array_pop;
use function array_sum;
use function arsort;
use function count;
use function end;
use function explode;
use function fclose;
use function feof;
use function fgets;
use function file_exists;
use function fopen;
use function fread;
use function fseek;
use function ftell;
use function hash_final;
use function hash_init;
use function hash_update;
use function implode;
use function in_array;
use function is_readable;
use function ltrim;
use function min;
use function preg_match;
use function preg_match_all;
use function preg_split;
use function rewind;
use function round;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strpos;
use function strrpos;
use function substr;
use function substr_count;
use function trim;

use const ARRAY_FILTER_USE_KEY;
use const PREG_OFFSET_CAPTURE;
use const SEEK_END;

/**
 * @phpstan-type FunctionCost array{function: string, percentage: float, time_ms?: float, calls: int, inclusive_percentage: float, inclusive_ms?: float}
 * @phpstan-type Stats array{
 *     total_lines: int,
 *     functions_count: int,
 *     user_functions: int,
 *     internal_functions: int,
 *     total_calls: int,
 *     execution_time_ms: float,
 *     peak_memory_mb: float,
 *     file_io_operations: int,
 *     database_operations: int,
 *     bottleneck_functions: list<FunctionCost>,
 *     top_inclusive: list<FunctionCost>,
 *     optimization_suggestions: list<string>,
 *     warning?: string
 * }
 */
final class CachegrindAnalyzer
{
    private const TOP_LIMIT = 5;
    private const FILE_INCLUSION = '/^(require|include)(_once)?::/';
    private const COST_LINE = '/^\d+(?:\s+\d+)+$/';
    private const OUT_OF_ORDER = 'Xdebug recorded calls out of call order, as it does with Fibers; times and percentages may be wrong.';

    private const REAL_FILE_IO_FUNCTIONS = [
        'fopen',
        'fread',
        'fwrite',
        'fclose',
        'readfile',
    ];

    private const DB_FUNCTIONS = [
        'mysqli_query',
        'mysqli_prepare',
        'mysqli_execute',
        'mysqli_stmt_execute',
        'PDO::query',
        'PDO::prepare',
        'PDO::exec',
        'PDOStatement::execute',
        'mysql_query',
        'pg_query',
        'sqlite_query',
    ];

    private const CHUNK_SIZE = 65536;
    private const SCAN_CHUNK_SIZE = 1048576;
    private const NEW_PROFILE = '==== NEW PROFILING FILE';
    private const MULTIPLE_RUNS = 'The file holds several profiled runs; only the last one was analyzed.';

    /** @var array<int, string> */
    private array $names = [];

    /** @var array<string, int> Uncompressed function name => id */
    private array $plainFunctions = [];

    /** @var array<string, int> Uncompressed file path => id */
    private array $plainFiles = [];

    /** @var array<int, int> Function id => file id */
    private array $fileIds = [];

    /** @var array<int, string> */
    private array $filePaths = [];

    /** @var array<int, int> */
    private array $selfCost = [];

    /** @var array<int, int> */
    private array $inclusiveCost = [];

    /** @var array<int, int> */
    private array $calls = [];

    /**
     * Calls whose block has been read but whose callee blocks have not all been read yet,
     * innermost last. Callee ids are compared as hashes so memory stays bounded by call depth.
     *
     * @var list<array{id: int, remaining: int, expected: string, actual: HashContext}>
     */
    private array $frames = [];

    /** @var array<int, int> Function id => number of frames running it */
    private array $active = [];
    private bool $inCallOrder = true;

    /**
     * Analyze a Cachegrind profile file and return aggregated statistics.
     *
     * Costs are aggregated over the whole profile; $includeVendor only decides which
     * functions are listed and counted.
     *
     * @return Stats
     */
    public function analyze(string $profileFile, string|null $includeVendor = null): array
    {
        if (! file_exists($profileFile) || ! is_readable($profileFile)) {
            throw new RuntimeException("Profile file not found or not readable: {$profileFile}");
        }

        $handle = fopen($profileFile, 'r');
        if ($handle === false) {
            throw new RuntimeException("Cannot open profile file: {$profileFile}");
        }

        $this->names = [];
        $this->fileIds = [];
        $this->plainFunctions = [];
        $this->plainFiles = [];
        $this->filePaths = [];
        $this->selfCost = [];
        $this->inclusiveCost = [];
        $this->calls = [];
        $this->frames = [];
        $this->active = [];
        $this->inCallOrder = true;

        /** @var Stats $stats */
        $stats = [
            'total_lines' => 0,
            'functions_count' => 0,
            'user_functions' => 0,
            'internal_functions' => 0,
            'total_calls' => 0,
            'execution_time_ms' => 0.0,
            'peak_memory_mb' => 0.0,
            'file_io_operations' => 0,
            'database_operations' => 0,
            'bottleneck_functions' => [],
            'top_inclusive' => [],
            'optimization_suggestions' => [],
        ];

        [$stats['total_lines'], $eventsOffset] = $this->scanLines($handle);
        [$timeColumn, $memoryColumn, $timeToMs] = $this->readEvents($handle, $eventsOffset);

        $summaryTime = null;
        $measuredMemoryMb = null;
        $multipleRuns = false;
        $partStarted = false;

        $self = 0;
        $callCost = 0;
        $calleeCount = 0;
        $expected = null;
        $pendingCost = null;
        $definedCallee = null;
        $awaitingFile = [];

        // Xdebug writes a call's block after the blocks of its callees, so reading
        // backwards visits every caller before its callees.
        foreach ($this->linesBackwards($handle) as $rawLine) {
            $line = trim($rawLine);
            if ($line === '') {
                continue;
            }

            if ($partStarted) {
                if (str_starts_with($line, self::NEW_PROFILE) || str_starts_with($line, '#')) {
                    continue;
                }

                $multipleRuns = true;
                break;
            }

            if (preg_match(self::COST_LINE, $line)) {
                $self += $pendingCost ?? 0;
                $pendingCost = (int) (preg_split('/\s+/', $line)[$timeColumn + 1] ?? 0);
                continue;
            }

            if (str_starts_with($line, 'calls=')) {
                $callCost += $pendingCost ?? 0;
                $pendingCost = null;
                $calleeCount++;
                $stats['total_calls']++;
                continue;
            }

            $self += $pendingCost ?? 0;
            $pendingCost = null;

            if (str_starts_with($line, 'cfn=')) {
                [$id, $name] = $this->reference(substr($line, 4), $this->plainFunctions);
                $expected ??= hash_init('xxh3');
                hash_update($expected, $id . ',');
                if ($name !== null) {
                    $this->names[$id] = $name;
                    $definedCallee = $id;
                }

                continue;
            }

            if (str_starts_with($line, 'fl=') || str_starts_with($line, 'cfl=')) {
                $isCallee = $line[0] === 'c';
                [$fileId, $path] = $this->reference(substr($line, $isCallee ? 4 : 3), $this->plainFiles);
                if ($path !== null) {
                    $this->filePaths[$fileId] = $path;
                }

                if ($definedCallee !== null) {
                    $this->fileIds[$definedCallee] = $fileId;
                    $definedCallee = null;
                }

                if ($isCallee) {
                    continue;
                }

                // A file applies to every function defined after it until the next fl=.
                foreach ($awaitingFile as $id) {
                    $this->fileIds[$id] = $fileId;
                }

                $awaitingFile = [];
                continue;
            }

            if (str_starts_with($line, 'fn=')) {
                [$id, $name] = $this->reference(substr($line, 3), $this->plainFunctions);
                if ($name !== null) {
                    $this->names[$id] = $name;
                    $awaitingFile[] = $id;
                }

                $this->enterBlock($id, $self, $callCost, $calleeCount, $expected === null ? '' : hash_final($expected));
                $self = 0;
                $callCost = 0;
                $calleeCount = 0;
                $expected = null;
                continue;
            }

            if (str_starts_with($line, 'version:')) {
                $partStarted = true;
                continue;
            }

            if (! str_starts_with($line, 'summary:') || $summaryTime !== null) {
                continue;
            }

            $summaryCols = preg_split('/\s+/', trim(substr($line, strlen('summary:')))) ?: [];
            $summaryTime = (int) ($summaryCols[$timeColumn] ?? 0);
            if ($memoryColumn === null || ! isset($summaryCols[$memoryColumn])) {
                continue;
            }

            $measuredMemoryMb = round((int) $summaryCols[$memoryColumn] / 1048576, 2);
        }

        fclose($handle);

        $listed = [];
        foreach ($this->names as $id => $name) {
            $file = isset($this->fileIds[$id]) ? ($this->filePaths[$this->fileIds[$id]] ?? null) : null;
            if (! $this->shouldIncludeProfileFile($file, $includeVendor)) {
                continue;
            }

            $stats['functions_count']++;
            if (str_starts_with($name, 'php::') || $name === '{main}' || preg_match(self::FILE_INCLUSION, $name)) {
                $stats['internal_functions']++;
            } else {
                $stats['user_functions']++;
            }

            $this->classifyOperations($name, $stats);

            if (! isset($this->calls[$id]) || preg_match(self::FILE_INCLUSION, $name)) {
                continue;
            }

            $listed[$id] = true;
        }

        $warnings = [];
        if (! $this->inCallOrder || $this->frames !== []) {
            $warnings[] = self::OUT_OF_ORDER;
        }

        if ($multipleRuns) {
            $warnings[] = self::MULTIPLE_RUNS;
        }

        if ($warnings !== []) {
            $stats['warning'] = implode(' ', $warnings);
        }

        if ($measuredMemoryMb !== null) {
            $stats['peak_memory_mb'] = $measuredMemoryMb;
        }

        $totalCost = $summaryTime !== null && $summaryTime > 0 ? $summaryTime : array_sum($this->selfCost);
        if ($totalCost <= 0) {
            return $stats;
        }

        $stats['execution_time_ms'] = $timeToMs !== null ? round($totalCost * $timeToMs, 3) : round($totalCost / 50000, 2);

        if ($measuredMemoryMb === null) {
            $baseMemory = 2.5;
            $functionMemory = $stats['functions_count'] * 0.1;
            $callMemory = $stats['total_calls'] * 0.001;
            $stats['peak_memory_mb'] = round($baseMemory + $functionMemory + $callMemory, 1);
        }

        $stats['bottleneck_functions'] = $this->top($this->selfCost, $listed, $totalCost, $timeToMs);

        $inclusiveListed = array_filter($listed, fn (int $id): bool => $this->names[$id] !== '{main}', ARRAY_FILTER_USE_KEY);
        $stats['top_inclusive'] = $this->top($this->inclusiveCost, $inclusiveListed, $totalCost, $timeToMs);

        return $stats;
    }

    /**
     * @param resource $handle
     *
     * @return array{int, int|null, float|null} time column, memory column, milliseconds per time unit
     */
    private function readEvents($handle, int|null $offset): array
    {
        $timeColumn = 0;
        $memoryColumn = null;
        $timeToMs = null;
        if ($offset !== null) {
            fseek($handle, $offset);
            $line = ltrim((string) fgets($handle));
            $columns = preg_split('/\s+/', trim(substr($line, strlen('events:'))));
            foreach ($columns ?: [] as $i => $col) {
                if (preg_match('/^Time_\((\d*)(ns|us|µs|ms|s)\)$/', $col, $unit)) {
                    $timeColumn = $i;
                    $multiplier = $unit[1] === '' ? 1 : (int) $unit[1];
                    $nsPerUnit = ['ns' => 1, 'us' => 1000, 'µs' => 1000, 'ms' => 1000000, 's' => 1000000000][$unit[2]];
                    $timeToMs = $multiplier * $nsPerUnit / 1000000.0;
                } elseif (str_starts_with($col, 'Memory_(')) {
                    $memoryColumn = $i;
                }
            }
        }

        return [$timeColumn, $memoryColumn, $timeToMs];
    }

    /**
     * The last `events:` line belongs to the last run, the one analyzed.
     *
     * @param resource $handle
     *
     * @return array{int, int|null} line count, offset of the last `events:` line
     */
    private function scanLines($handle): array
    {
        rewind($handle);
        $newlines = 0;
        $eventsOffset = null;
        $carry = '';
        $carryStart = 0;
        while (! feof($handle)) {
            $chunk = (string) fread($handle, self::SCAN_CHUNK_SIZE);
            $newlines += substr_count($chunk, "\n");
            $buffer = $carry . $chunk;
            $cut = strrpos($buffer, "\n");
            if ($cut === false) {
                $carry = $buffer;
                continue;
            }

            $eventsOffset = $this->lastEventsOffset(substr($buffer, 0, $cut + 1), $carryStart) ?? $eventsOffset;
            $carryStart += $cut + 1;
            $carry = substr($buffer, $cut + 1);
        }

        $eventsOffset = $this->lastEventsOffset($carry, $carryStart) ?? $eventsOffset;

        return [$newlines + 1, $eventsOffset];
    }

    private function lastEventsOffset(string $lines, int $start): int|null
    {
        if (! preg_match_all('/^[ \t]*events:/m', $lines, $matches, PREG_OFFSET_CAPTURE)) {
            return null;
        }

        return $start + $matches[0][array_key_last($matches[0])][1];
    }

    /**
     * @param resource $handle
     *
     * @return Generator<int, string>
     */
    private function linesBackwards($handle): Generator
    {
        fseek($handle, 0, SEEK_END);
        $position = (int) ftell($handle);
        $carry = '';
        while ($position > 0) {
            $length = min(self::CHUNK_SIZE, $position);
            $position -= $length;
            fseek($handle, $position);
            $lines = explode("\n", (string) fread($handle, $length) . $carry);
            $carry = $lines[0];
            for ($i = count($lines) - 1; $i > 0; $i--) {
                yield $lines[$i];
            }
        }

        yield $carry;
    }

    /**
     * Resolves `(N) name`, `(N)` or an uncompressed `name`; uncompressed names get negative ids.
     *
     * @param array<string, int> $plain
     *
     * @return array{int, string|null} id, and the name when this record defines it
     */
    private function reference(string $value, array &$plain): array
    {
        if (preg_match('/^\((\d+)\)(?:\s+(.+))?$/', $value, $m)) {
            return [(int) $m[1], $m[2] ?? null];
        }

        $plain[$value] ??= -1 - count($plain);

        return [$plain[$value], $value];
    }

    private function enterBlock(int $id, int $self, int $callCost, int $calleeCount, string $expected): void
    {
        $this->selfCost[$id] = ($this->selfCost[$id] ?? 0) + $self;
        $this->calls[$id] = ($this->calls[$id] ?? 0) + 1;
        $this->inclusiveCost[$id] ??= 0;
        if (($this->active[$id] ?? 0) === 0) {
            $this->inclusiveCost[$id] += $self + $callCost;
        }

        $caller = array_key_last($this->frames);
        if ($caller !== null) {
            hash_update($this->frames[$caller]['actual'], $id . ',');
            $this->frames[$caller]['remaining']--;
        }

        if ($calleeCount > 0) {
            $this->frames[] = ['id' => $id, 'remaining' => $calleeCount, 'expected' => $expected, 'actual' => hash_init('xxh3')];
            $this->active[$id] = ($this->active[$id] ?? 0) + 1;

            return;
        }

        while (($frame = end($this->frames)) !== false && $frame['remaining'] === 0) {
            array_pop($this->frames);
            $this->active[$frame['id']]--;
            if (hash_final($frame['actual']) === $frame['expected']) {
                continue;
            }

            $this->inCallOrder = false;
        }
    }

    /**
     * @param array<int, int>  $costs
     * @param array<int, true> $listed
     *
     * @return list<FunctionCost>
     */
    private function top(array $costs, array $listed, int $totalCost, float|null $timeToMs): array
    {
        arsort($costs);
        $top = [];
        foreach (array_keys($costs) as $id) {
            if (! isset($listed[$id])) {
                continue;
            }

            $self = $this->selfCost[$id];
            $inclusive = $this->inclusiveCost[$id];
            $entry = ['function' => $this->names[$id], 'percentage' => round($self / $totalCost * 100, 1)];
            if ($timeToMs !== null) {
                $entry['time_ms'] = round($self * $timeToMs, 3);
            }

            $entry['calls'] = $this->calls[$id];
            $entry['inclusive_percentage'] = round($inclusive / $totalCost * 100, 1);
            if ($timeToMs !== null) {
                $entry['inclusive_ms'] = round($inclusive * $timeToMs, 3);
            }

            $top[] = $entry;
            if (count($top) >= self::TOP_LIMIT) {
                break;
            }
        }

        return $top;
    }

    private function shouldIncludeProfileFile(string|null $file, string|null $includeVendor): bool
    {
        if ($file === null || $file === '' || $file === 'php:internal') {
            return true;
        }

        $normalised = str_replace('\\', '/', $file);
        $vendorPos = strpos($normalised, '/vendor/');
        if ($vendorPos === false) {
            return true;
        }

        if ($includeVendor === null || trim($includeVendor) === '') {
            return false;
        }

        $relative = substr($normalised, $vendorPos + strlen('/vendor/'));
        $segments = explode('/', $relative);
        if (count($segments) < 2) {
            return VendorFilter::matchesPackage('*/*', $includeVendor);
        }

        return VendorFilter::matchesPackage($segments[0] . '/' . $segments[1], $includeVendor);
    }

    /** @param Stats $stats */
    private function classifyOperations(string $functionName, array &$stats): void
    {
        if (preg_match(self::FILE_INCLUSION, $functionName)) {
            return;
        }

        $cleanFunctionName = $functionName;
        if (strpos($cleanFunctionName, 'php::') === 0) {
            $cleanFunctionName = substr($cleanFunctionName, 5);
        }

        $functionBase = explode('(', $cleanFunctionName)[0];
        $functionBase = explode('->', $functionBase)[0];

        if (in_array($functionBase, self::REAL_FILE_IO_FUNCTIONS, true)) {
            $stats['file_io_operations']++;
        }

        if (! in_array($functionBase, self::DB_FUNCTIONS, true)) {
            return;
        }

        $stats['database_operations']++;
    }
}
