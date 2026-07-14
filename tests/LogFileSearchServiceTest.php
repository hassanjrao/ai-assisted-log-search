<?php

namespace Hassanjrao\AiLogSearch\Tests;

use Hassanjrao\AiLogSearch\Services\LogFileSearchService;
use PHPUnit\Framework\TestCase;

class LogFileSearchServiceTest extends TestCase
{
    /** @var string */
    protected $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ai-log-search-' . uniqid();
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach ((array) glob($this->dir . DIRECTORY_SEPARATOR . '*') as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
    }

    protected function service(array $limits = []): LogFileSearchService
    {
        return new LogFileSearchService($this->dir, $limits, true);
    }

    protected function writeLog(string $name, string $content): void
    {
        file_put_contents($this->dir . DIRECTORY_SEPARATOR . $name, $content);
    }

    protected function sampleLog(): string
    {
        return implode("\n", [
            '[2026-07-14 09:00:01] production.INFO: Job started',
            '[2026-07-14 09:05:00] production.ERROR: Payment failed for order 555',
            '#0 /app/Jobs/PaymentJob.php(42): charge()',
            '#1 {main}',
            '[2026-07-14 10:00:00] production.WARNING: Slow query detected',
            '[2026-07-14 11:00:00] production.ERROR: Payment failed again',
        ]) . "\n";
    }

    public function testFindsEntriesNewestFirst(): void
    {
        $this->writeLog('laravel.log', $this->sampleLog());

        $result = $this->service()->search('laravel.log', []);

        $this->assertCount(4, $result['entries']);
        $this->assertTrue($result['eof']);
        $this->assertSame('2026-07-14 11:00:00', $result['entries'][0]['timestamp']);
        $this->assertSame('2026-07-14 09:00:01', $result['entries'][3]['timestamp']);
    }

    public function testLevelFilter(): void
    {
        $this->writeLog('laravel.log', $this->sampleLog());

        $result = $this->service()->search('laravel.log', ['levels' => ['ERROR']]);

        $this->assertCount(2, $result['entries']);
        foreach ($result['entries'] as $entry) {
            $this->assertSame('ERROR', $entry['level']);
        }
    }

    public function testKeywordFilterMatchesStackTraceLines(): void
    {
        $this->writeLog('laravel.log', $this->sampleLog());

        $result = $this->service()->search('laravel.log', ['keywords' => ['PaymentJob']]);

        $this->assertCount(1, $result['entries']);
        $this->assertStringContainsString('PaymentJob', $result['entries'][0]['raw']);
    }

    public function testDateRangeFilter(): void
    {
        $this->writeLog('laravel.log', $this->sampleLog());

        $result = $this->service()->search('laravel.log', [
            'date_from' => '2026-07-14 09:30:00',
            'date_to'   => '2026-07-14 10:30:00',
        ]);

        $this->assertCount(1, $result['entries']);
        $this->assertSame('WARNING', $result['entries'][0]['level']);
    }

    public function testMultiLineEntriesAreGrouped(): void
    {
        $this->writeLog('laravel.log', $this->sampleLog());

        $result = $this->service()->search('laravel.log', ['keywords' => ['order 555']]);

        $this->assertCount(1, $result['entries']);
        $this->assertStringContainsString('#1 {main}', $result['entries'][0]['raw']);
    }

    public function testPathTraversalIsRejected(): void
    {
        $this->writeLog('laravel.log', $this->sampleLog());

        $result = $this->service()->search('../../etc/passwd.log', []);
        $this->assertCount(0, $result['entries']);

        $result = $this->service()->search('.env', []);
        $this->assertCount(0, $result['entries']);
    }

    public function testPagingResumesFromOffset(): void
    {
        $this->writeLog('laravel.log', $this->sampleLog());

        $page1 = $this->service()->search('laravel.log', [], 0, 2);
        $this->assertCount(2, $page1['entries']);
        $this->assertFalse($page1['eof']);

        $page2 = $this->service()->search('laravel.log', [], $page1['next_offset'], 2);
        $this->assertCount(2, $page2['entries']);

        $timestamps = array_merge(
            array_column($page1['entries'], 'timestamp'),
            array_column($page2['entries'], 'timestamp')
        );
        $this->assertSame([
            '2026-07-14 11:00:00',
            '2026-07-14 10:00:00',
            '2026-07-14 09:05:00',
            '2026-07-14 09:00:01',
        ], $timestamps);
    }

    public function testRedaction(): void
    {
        $this->writeLog('laravel.log', implode("\n", [
            '[2026-07-14 09:00:00] production.ERROR: user john@example.com token=abc123secret card 4111111111111111',
        ]) . "\n");

        $result = $this->service()->search('laravel.log', []);

        $raw = $result['entries'][0]['raw'];
        $this->assertStringNotContainsString('john@example.com', $raw);
        $this->assertStringNotContainsString('abc123secret', $raw);
        $this->assertStringNotContainsString('4111111111111111', $raw);
    }

    public function testNormalizeFilterWhitelistsLevels(): void
    {
        $normalized = $this->service()->normalizeFilter([
            'levels'   => ['error', 'BOGUS', 'Critical'],
            'keywords' => ['  hello ', ''],
        ]);

        $this->assertSame(['ERROR', 'CRITICAL'], $normalized['levels']);
        $this->assertSame(['hello'], $normalized['keywords']);
    }

    public function testListFiles(): void
    {
        $this->writeLog('laravel.log', $this->sampleLog());
        $this->writeLog('notes.txt', 'not a log');

        $files = $this->service()->listFiles();

        $this->assertCount(1, $files);
        $this->assertSame('laravel.log', $files[0]['name']);
        $this->assertArrayHasKey('size_human', $files[0]);
    }
}
