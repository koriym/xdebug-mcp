<?php

declare(strict_types=1);

namespace Koriym\XdebugMcp\Tests\Unit\Profiler;

use Koriym\XdebugMcp\Profiler\CachegrindAnalyzer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function array_column;
use function dirname;

#[CoversClass(CachegrindAnalyzer::class)]
final class CachegrindAnalyzerTest extends TestCase
{
    private string $fixture;

    protected function setUp(): void
    {
        $this->fixture = dirname(__DIR__, 2) . '/fixtures/cachegrind_test.out';
    }

    #[Test]
    public function analyzesCachegrindFixture(): void
    {
        $analyzer = new CachegrindAnalyzer();
        $result = $analyzer->analyze($this->fixture);

        $this->assertSame(54, $result['total_lines']);
        $this->assertSame(5, $result['functions_count']);
        $this->assertSame(2, $result['user_functions']);
        $this->assertSame(3, $result['internal_functions']);
        $this->assertSame(5, $result['total_calls']);
        $this->assertSame(0.89, $result['execution_time_ms']);
        $this->assertSame(2.0, $result['peak_memory_mb']);
        $this->assertSame(1, $result['file_io_operations']);
        $this->assertSame(0, $result['database_operations']);
        $this->assertSame([], $result['optimization_suggestions']);

        $functions = array_column($result['bottleneck_functions'], 'function');
        $this->assertSame(['{main}', 'main', 'process', 'php::fopen', 'php::strlen'], $functions);
        $this->assertSame(
            ['function' => '{main}', 'percentage' => 44.9, 'time_ms' => 0.4, 'calls' => 1, 'inclusive_percentage' => 100.0, 'inclusive_ms' => 0.89],
            $result['bottleneck_functions'][0],
        );
    }

    #[Test]
    public function inclusiveCostKeepsExcludedVendorCallees(): void
    {
        $analyzer = new CachegrindAnalyzer();
        $result = $analyzer->analyze($this->fixture);

        $functions = array_column($result['top_inclusive'], 'function');
        $this->assertSame(['main', 'process', 'php::fopen', 'php::strlen'], $functions);
        $this->assertSame(55.1, $result['top_inclusive'][0]['inclusive_percentage']);
        $this->assertSame(0.49, $result['top_inclusive'][0]['inclusive_ms']);
    }

    #[Test]
    public function countsRecursiveCallsOnce(): void
    {
        $fixture = dirname(__DIR__, 2) . '/fixtures/cachegrind_recursion_test.out';
        $analyzer = new CachegrindAnalyzer();
        $result = $analyzer->analyze($fixture);

        $inclusive = array_column($result['top_inclusive'], 'inclusive_percentage', 'function');
        $calls = array_column($result['top_inclusive'], 'calls', 'function');

        $this->assertSame(['f' => 73.2, 'a' => 14.6, 'b' => 7.3], $inclusive);
        $this->assertSame(['f' => 3, 'a' => 2, 'b' => 1], $calls);
    }

    #[Test]
    public function listsFunctionsNamedLikeFileInclusions(): void
    {
        $fixture = dirname(__DIR__, 2) . '/fixtures/cachegrind_inclusion_test.out';
        $analyzer = new CachegrindAnalyzer();
        $result = $analyzer->analyze($fixture);

        $this->assertSame(['Loader->includeFiles'], array_column($result['top_inclusive'], 'function'));
        $this->assertSame(1, $result['user_functions']);
    }

    #[Test]
    public function warnsWhenCallsAreOutOfOrder(): void
    {
        $fixture = dirname(__DIR__, 2) . '/fixtures/cachegrind_out_of_order_test.out';
        $analyzer = new CachegrindAnalyzer();
        $result = $analyzer->analyze($fixture);

        $this->assertArrayHasKey('warning', $result);
        $this->assertArrayNotHasKey('warning', $analyzer->analyze($this->fixture));
    }

    #[Test]
    public function analyzesOnlyTheLastOfAppendedRuns(): void
    {
        $fixture = dirname(__DIR__, 2) . '/fixtures/cachegrind_appended_test.out';
        $result = (new CachegrindAnalyzer())->analyze($fixture);

        $this->assertSame(['b', 'php::usleep'], array_column($result['top_inclusive'], 'function'));
        $this->assertSame(2.625, $result['execution_time_ms']);
        $this->assertSame(2, $result['total_calls']);
        $this->assertStringContainsString('only the last one was analyzed', $result['warning'] ?? '');
    }

    #[Test]
    public function warnsAboutAppendedRunsBeforeACommentLine(): void
    {
        $fixture = dirname(__DIR__, 2) . '/fixtures/cachegrind_appended_comment_test.out';
        $result = (new CachegrindAnalyzer())->analyze($fixture);

        $this->assertStringContainsString('only the last one was analyzed', $result['warning'] ?? '');
    }

    #[Test]
    public function analyzesUncompressedNamesAndIndentedHeaders(): void
    {
        $fixture = dirname(__DIR__, 2) . '/fixtures/cachegrind_uncompressed_test.out';
        $analyzer = new CachegrindAnalyzer();
        $result = $analyzer->analyze($fixture);

        $this->assertSame(['work', '{main}'], array_column($result['bottleneck_functions'], 'function'));
        $this->assertSame(0.007, $result['top_inclusive'][0]['inclusive_ms']);
        $this->assertSame(2.0, $result['peak_memory_mb']);

        $withVendor = $analyzer->analyze($fixture, 'acme/*');
        $this->assertSame(['work', 'Acme\\Lib::second', 'Acme\\Lib::first', '{main}'], array_column($withVendor['bottleneck_functions'], 'function'));
    }

    #[Test]
    public function doesNotWarnAboutACommentBeforeTheHeader(): void
    {
        $fixture = dirname(__DIR__, 2) . '/fixtures/cachegrind_comment_header_test.out';

        $this->assertArrayNotHasKey('warning', (new CachegrindAnalyzer())->analyze($fixture));
    }

    #[Test]
    public function returnsEmptyListsWhenNoTimeWasRecorded(): void
    {
        $fixture = dirname(__DIR__, 2) . '/fixtures/cachegrind_zero_test.out';
        $analyzer = new CachegrindAnalyzer();
        $result = $analyzer->analyze($fixture);

        $this->assertSame([], $result['bottleneck_functions']);
        $this->assertSame([], $result['top_inclusive']);
        $this->assertSame(2.0, $result['peak_memory_mb']);
    }

    #[Test]
    public function includeVendorIncludesMatchingPackage(): void
    {
        $analyzer = new CachegrindAnalyzer();
        $result = $analyzer->analyze($this->fixture, 'test/*');

        $this->assertSame(6, $result['functions_count']);
        $this->assertSame(3, $result['user_functions']);
        $this->assertSame(3, $result['internal_functions']);

        $functions = array_column($result['bottleneck_functions'], 'function');
        $this->assertContains('Test\\Package\\Helper::help', $functions);
    }

    #[Test]
    public function includeVendorExcludesNonMatchingPackage(): void
    {
        $analyzer = new CachegrindAnalyzer();
        $result = $analyzer->analyze($this->fixture, 'other/*');

        $this->assertSame(5, $result['functions_count']);

        $functions = array_column($result['bottleneck_functions'], 'function');
        $this->assertNotContains('Test\\Package\\Helper::help', $functions);
    }

    #[Test]
    public function countsPdoStaticMethodsAsDatabaseOperations(): void
    {
        $fixture = dirname(__DIR__, 2) . '/fixtures/cachegrind_pdo_test.out';
        $analyzer = new CachegrindAnalyzer();
        $result = $analyzer->analyze($fixture);

        $this->assertSame(1, $result['database_operations']);
        $this->assertSame(0, $result['file_io_operations']);

        $functions = array_column($result['bottleneck_functions'], 'function');
        $this->assertContains('PDO::query', $functions);
    }

    #[Test]
    public function resolvesBareFunctionAliasReferences(): void
    {
        $fixture = dirname(__DIR__, 2) . '/fixtures/cachegrind_alias_test.out';
        $analyzer = new CachegrindAnalyzer();
        $result = $analyzer->analyze($fixture);

        $this->assertSame(3, $result['functions_count']);
        $this->assertSame(2, $result['user_functions']);
        $this->assertSame(1, $result['internal_functions']);

        $functions = array_column($result['bottleneck_functions'], 'function');
        $this->assertSame(['Service::run', 'Service::helper', 'php::strlen'], $functions);

        $run = $result['bottleneck_functions'][0];
        $this->assertSame(0.75, $run['time_ms']);
        $this->assertSame(3, $run['calls']);
    }

    #[Test]
    public function throwsExceptionForMissingFile(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Profile file not found or not readable');

        $analyzer = new CachegrindAnalyzer();
        $analyzer->analyze('/nonexistent/cachegrind.out');
    }
}
