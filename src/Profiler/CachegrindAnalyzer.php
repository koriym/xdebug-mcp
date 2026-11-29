<?php

declare(strict_types=1);

namespace Koriym\XdebugMcp\Profiler;

use Koriym\XdebugMcp\Utilities\VendorFilter;
use RuntimeException;

use function array_filter;
use function array_keys;
use function array_pop;
use function array_slice;
use function array_sum;
use function arsort;
use function count;
use function explode;
use function fclose;
use function fgets;
use function file_exists;
use function fopen;
use function in_array;
use function is_readable;
use function preg_match;
use function preg_split;
use function round;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strpos;
use function substr;
use function trim;

use const ARRAY_FILTER_USE_KEY;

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

    /** @var array<string, string> */
    private array $names = [];

    /** @var array<string, string|null> */
    private array $files = [];

    /** @var array<string, int> */
    private array $selfCost = [];

    /** @var array<string, int> */
    private array $inclusiveCost = [];

    /** @var array<string, int> */
    private array $calls = [];

    /**
     * Per finished subtree not yet claimed by its caller: function id => inclusive cost
     * of its outermost occurrences inside that subtree, so recursion is counted once.
     *
     * @var list<array<string, int>>
     */
    private array $pending = [];

    /** @var list<string> Function id at the root of each pending subtree */
    private array $pendingRoots = [];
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

        $this->names = [];
        $this->files = [];
        $this->selfCost = [];
        $this->inclusiveCost = [];
        $this->calls = [];
        $this->pending = [];
        $this->pendingRoots = [];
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

        $timeColumn = 0;
        $memoryColumn = null;
        $timeToMs = null;
        $summaryTime = null;
        $measuredMemoryMb = null;
        $newlineCount = 0;

        $fileAliases = [];
        $currentFile = null;
        $calleeFile = null;
        $calleeId = null;

        $blockFunction = null;
        $blockSelf = 0;
        $blockCallCost = 0;
        $blockCallees = [];
        $nextIsCallCost = false;

        $handle = fopen($profileFile, 'r');
        if ($handle === false) {
            throw new RuntimeException("Cannot open profile file: {$profileFile}");
        }

        while (($rawLine = fgets($handle)) !== false) {
            if (str_ends_with($rawLine, "\n")) {
                $newlineCount++;
            }

            $line = trim($rawLine);

            if (preg_match(self::COST_LINE, $line)) {
                if ($blockFunction === null) {
                    continue;
                }

                $cost = (int) (preg_split('/\s+/', $line)[$timeColumn + 1] ?? 0);
                if ($nextIsCallCost) {
                    $blockCallCost += $cost;
                    $blockCallees[] = (string) $calleeId;
                    $nextIsCallCost = false;
                } else {
                    $blockSelf += $cost;
                }

                continue;
            }

            if (str_starts_with($line, 'calls=')) {
                $stats['total_calls']++;
                $nextIsCallCost = true;
                continue;
            }

            if (preg_match('/^(c?)fl=\((\d+)\)(?:\s+(.+))?$/', $line, $m)) {
                if (isset($m[3])) {
                    $fileAliases[$m[2]] = $m[3];
                }

                $file = $fileAliases[$m[2]] ?? null;
                if ($m[1] === 'c') {
                    $calleeFile = $file;
                } else {
                    $currentFile = $file;
                    $calleeFile = $file;
                }

                continue;
            }

            if (preg_match('/^cfn=\((\d+)\)(?:\s+(.+))?$/', $line, $m)) {
                $calleeId = $m[1];
                if (isset($m[2])) {
                    $this->define($m[1], $m[2], $calleeFile);
                }

                continue;
            }

            if (preg_match('/^fn=\((\d+)\)(?:\s+(.+))?$/', $line, $m)) {
                if ($blockFunction !== null) {
                    $this->closeBlock($blockFunction, $blockSelf, $blockCallCost, $blockCallees);
                }

                if (isset($m[2])) {
                    $this->define($m[1], $m[2], $currentFile);
                }

                $blockFunction = isset($this->names[$m[1]]) ? $m[1] : null;
                $blockSelf = 0;
                $blockCallCost = 0;
                $blockCallees = [];
                $nextIsCallCost = false;
                continue;
            }

            if (str_starts_with($line, 'events:')) {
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

                continue;
            }

            if (! str_starts_with($line, 'summary:')) {
                continue;
            }

            $summaryCols = preg_split('/\s+/', trim(substr($line, strlen('summary:')))) ?: [];
            if (isset($summaryCols[$timeColumn])) {
                $summaryTime = (int) $summaryCols[$timeColumn];
            }

            if ($memoryColumn === null || ! isset($summaryCols[$memoryColumn])) {
                continue;
            }

            $measuredMemoryMb = round((int) $summaryCols[$memoryColumn] / 1048576, 2);
        }

        fclose($handle);

        if ($blockFunction !== null) {
            $this->closeBlock($blockFunction, $blockSelf, $blockCallCost, $blockCallees);
        }

        $stats['total_lines'] = $newlineCount + 1;

        $listed = [];
        foreach ($this->names as $id => $name) {
            if (! $this->shouldIncludeProfileFile($this->files[$id] ?? null, $includeVendor)) {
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

        if (! $this->inCallOrder) {
            $stats['warning'] = self::OUT_OF_ORDER;
        }

        $totalCost = $summaryTime !== null && $summaryTime > 0 ? $summaryTime : array_sum($this->selfCost);
        if ($measuredMemoryMb !== null) {
            $stats['peak_memory_mb'] = $measuredMemoryMb;
        }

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

        $inclusiveListed = array_filter($listed, fn (string $id): bool => $this->names[$id] !== '{main}', ARRAY_FILTER_USE_KEY);
        $stats['top_inclusive'] = $this->top($this->inclusiveCost, $inclusiveListed, $totalCost, $timeToMs);

        return $stats;
    }

    private function define(string $id, string $name, string|null $file): void
    {
        if (isset($this->names[$id])) {
            return;
        }

        $this->names[$id] = $name;
        $this->files[$id] = $file;
    }

    /**
     * Xdebug writes one block per call, after the blocks of its callees, so a block
     * claims the most recent unclaimed subtrees as its children.
     *
     * @param list<string> $callees
     */
    private function closeBlock(string $id, int $self, int $callCost, array $callees): void
    {
        $inclusive = $self + $callCost;
        $this->selfCost[$id] = ($this->selfCost[$id] ?? 0) + $self;
        $this->calls[$id] = ($this->calls[$id] ?? 0) + 1;

        $merged = [];
        $claimed = [];
        $count = count($callees);
        if ($count > 0 && array_slice($this->pendingRoots, -$count) === $callees) {
            for ($i = 0; $i < $count; $i++) {
                $claimed[] = array_pop($this->pending);
                array_pop($this->pendingRoots);
            }
        } elseif ($count > 0) {
            $this->inCallOrder = false;
        }

        while (($child = array_pop($claimed)) !== null) {
            if (count($child) > count($merged)) {
                [$merged, $child] = [$child, $merged];
            }

            foreach ($child as $fn => $cost) {
                $merged[$fn] = ($merged[$fn] ?? 0) + $cost;
            }
        }

        $this->inclusiveCost[$id] = ($this->inclusiveCost[$id] ?? 0) + $inclusive - ($merged[$id] ?? 0);
        $merged[$id] = $inclusive;
        $this->pending[] = $merged;
        $this->pendingRoots[] = $id;
    }

    /**
     * @param array<string, int>  $costs
     * @param array<string, true> $listed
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
