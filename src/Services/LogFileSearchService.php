<?php

namespace Hassanjrao\AiLogSearch\Services;

use Carbon\Carbon;

/**
 * Streams and searches log FILES without ever loading a whole file into
 * memory. Designed for very large daily logs (hundreds of MB):
 *
 *   - reads in fixed-size chunks from the END of the file toward the start
 *     (flat memory regardless of file size, newest entries first);
 *   - groups lines into log ENTRIES (a "[timestamp] env.LEVEL: ..." header
 *     plus its following stack-trace / context lines);
 *   - applies a structured filter (levels, date range, keywords);
 *   - is bounded per request by a match limit AND a byte-scan budget, and
 *     returns a byte offset so the caller can page through ("load more").
 */
class LogFileSearchService
{
    public const DEFAULT_LIMIT = 200;

    /** Valid Monolog / Laravel levels. */
    public const VALID_LEVELS = [
        'DEBUG', 'INFO', 'NOTICE', 'WARNING', 'ERROR', 'CRITICAL', 'ALERT', 'EMERGENCY',
    ];

    /** @var string */
    protected $logDir;

    /** @var int Max entries returned per request. */
    protected $entriesPerPage;

    /** @var int Max bytes scanned per request, so a single call stays fast on huge files. */
    protected $byteBudget;

    /** @var int */
    protected $maxBlockLen;

    /** @var int */
    protected $maxBlockLines;

    /** @var int */
    protected $maxMessageLen;

    /** @var bool */
    protected $redactEnabled;

    /**
     * @param string|null $logDir Directory holding *.log files. Defaults to
     *                            config('ai-log-search.log_dir') or storage_path('logs').
     * @param array       $limits Overrides for the config('ai-log-search.limits') values.
     * @param bool|null   $redact Mask likely PII/secrets in returned entries.
     */
    public function __construct(?string $logDir = null, array $limits = [], ?bool $redact = null)
    {
        $config = $this->laravelConfig();

        $this->logDir = $logDir
            ?: ($config['log_dir'] ?? null)
            ?: (function_exists('storage_path') ? storage_path('logs') : sys_get_temp_dir());

        $limits = $limits + (array) ($config['limits'] ?? []);

        $this->entriesPerPage = (int) ($limits['entries_per_page'] ?? self::DEFAULT_LIMIT);
        $this->byteBudget     = (int) ($limits['byte_budget'] ?? 52428800);
        $this->maxBlockLen    = (int) ($limits['max_block_len'] ?? 6000);
        $this->maxBlockLines  = (int) ($limits['max_block_lines'] ?? 300);
        $this->maxMessageLen  = (int) ($limits['max_message_len'] ?? 400);

        $this->redactEnabled = $redact !== null ? $redact : (bool) ($config['redact'] ?? true);
    }

    public function maxEntriesPerPage(): int
    {
        return $this->entriesPerPage;
    }

    /**
     * List the available log files (metadata only — never their contents).
     *
     * @return array<int,array{name:string,size:int,size_human:string,modified:string}>
     */
    public function listFiles(): array
    {
        $files = glob($this->logDir . DIRECTORY_SEPARATOR . '*.log');
        if (!$files) {
            return [];
        }

        $out = [];
        foreach ($files as $file) {
            $size = @filesize($file) ?: 0;
            $out[] = [
                'name'       => basename($file),
                'size'       => $size,
                'size_human' => $this->humanBytes($size),
                'modified'   => date('Y-m-d H:i:s', @filemtime($file) ?: time()),
            ];
        }

        // Newest first.
        usort($out, function ($a, $b) {
            return strcmp($b['modified'], $a['modified']);
        });

        return $out;
    }

    /**
     * Search one log file (newest matching entries first).
     *
     * @param  string   $fileName Base name of a file inside the logs directory.
     * @param  array    $filter   Filter (see normalizeFilter()).
     * @param  int      $offset   Resume byte position for paging (0 = start from end of file).
     * @param  int|null $limit    Max entries to return (capped at entries_per_page).
     * @return array{entries:array,next_offset:int,eof:bool,file_size:int,scanned_bytes:int}
     */
    public function search(string $fileName, array $filter, int $offset = 0, ?int $limit = null): array
    {
        $limit = max(1, min((int) ($limit ?: $this->entriesPerPage), $this->entriesPerPage));
        $filter = $this->normalizeFilter($filter);

        $path = $this->resolvePath($fileName);
        if ($path === null) {
            return $this->emptyResult(0, true, 0);
        }

        $size = filesize($path);
        if ($size === 0) {
            return $this->emptyResult(0, true, 0);
        }

        $fh = fopen($path, 'rb');
        if (!$fh) {
            return $this->emptyResult($size, true, $size);
        }

        $cursor = $offset > 0 ? min($offset, $size) : $size;

        return $this->scanNewestFirst($fh, $filter, $limit, $cursor, $size);
    }

    /**
     * Scan a log file from the end toward the beginning, returning matches newest-first.
     *
     * @param resource $fh
     */
    protected function scanNewestFirst($fh, array $filter, int $limit, int $cursor, int $size): array
    {
        $entries = [];
        $bytesRead = 0;
        $chunkSize = 65536;
        $carry = '';
        $pendingLines = [];

        while ($cursor > 0 && count($entries) < $limit && $bytesRead < $this->byteBudget) {
            $readSize = min($chunkSize, $cursor);
            $readStart = $cursor - $readSize;
            fseek($fh, $readStart);
            $chunk = fread($fh, $readSize);

            if ($chunk === false || $chunk === '') {
                break;
            }

            $bytesRead += strlen($chunk);
            $cursor = $readStart;

            $data = $chunk . $carry;
            $lines = explode("\n", $data);
            $carry = array_shift($lines);

            for ($i = count($lines) - 1; $i >= 0; $i--) {
                $text = rtrim($lines[$i], "\r");
                if ($text === '') {
                    continue;
                }

                $header = $this->parseHeader($text);
                if ($header !== null) {
                    $entryLines = array_merge([$text], array_reverse($pendingLines));
                    $pendingLines = [];

                    if (count($entryLines) > $this->maxBlockLines) {
                        $entryLines = array_slice($entryLines, 0, $this->maxBlockLines);
                    }

                    $block = [
                        'offset'    => $this->offsetOfLineInBackwardChunk($readStart, $lines, $i),
                        'timestamp' => $header['timestamp'],
                        'level'     => $header['level'],
                        'lines'     => $entryLines,
                    ];

                    if ($this->matchesBlock($block, $filter)) {
                        $entries[] = $this->formatEntry($block);
                        if (count($entries) >= $limit) {
                            return $this->finish(
                                $fh,
                                $entries,
                                $block['offset'],
                                false,
                                $size,
                                $bytesRead
                            );
                        }
                    }
                } else {
                    $pendingLines[] = $text;
                    if (count($pendingLines) > $this->maxBlockLines) {
                        array_shift($pendingLines);
                    }
                }
            }

            if ($bytesRead >= $this->byteBudget) {
                return $this->finish($fh, $entries, $cursor, false, $size, $bytesRead);
            }
        }

        if ($carry !== '') {
            $text = rtrim($carry, "\r");
            if ($text !== '') {
                $header = $this->parseHeader($text);
                if ($header !== null) {
                    $entryLines = array_merge([$text], array_reverse($pendingLines));
                    if (count($entryLines) > $this->maxBlockLines) {
                        $entryLines = array_slice($entryLines, 0, $this->maxBlockLines);
                    }

                    $block = [
                        'offset'    => 0,
                        'timestamp' => $header['timestamp'],
                        'level'     => $header['level'],
                        'lines'     => $entryLines,
                    ];

                    if ($this->matchesBlock($block, $filter) && count($entries) < $limit) {
                        $entries[] = $this->formatEntry($block);
                    }
                }
            }
        }

        return $this->finish($fh, $entries, 0, true, $size, $bytesRead);
    }

    protected function offsetOfLineInBackwardChunk(int $readStart, array $lines, int $index): int
    {
        $offset = $readStart;
        for ($j = 0; $j < $index; $j++) {
            $offset += strlen($lines[$j]) + 1;
        }

        return $offset;
    }

    /**
     * Clean and constrain an incoming (possibly AI- or client-supplied) filter.
     */
    public function normalizeFilter(array $filter): array
    {
        $levels = [];
        foreach ((array) ($filter['levels'] ?? []) as $level) {
            $level = strtoupper(trim((string) $level));
            if (in_array($level, self::VALID_LEVELS, true)) {
                $levels[] = $level;
            }
        }

        $keywords = [];
        foreach ((array) ($filter['keywords'] ?? []) as $keyword) {
            $keyword = trim((string) $keyword);
            if ($keyword !== '') {
                $keywords[] = $keyword;
            }
        }

        return [
            'levels'    => array_values(array_unique($levels)),
            'keywords'  => array_values(array_unique($keywords)),
            'date_from' => $this->parseDate($filter['date_from'] ?? null),
            'date_to'   => $this->parseDate($filter['date_to'] ?? null),
        ];
    }

    // --- Internals -----------------------------------------------------------

    protected function parseHeader(string $line): ?array
    {
        // e.g. [2026-06-30 15:33:12] production.ERROR: message {context}
        if (preg_match('/^\[(\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2})(?:\.\d+)?(?:[+\-]\d{2}:?\d{2})?\]\s+[^\s.]+\.([A-Z]+):/', $line, $m)) {
            return [
                'timestamp' => str_replace('T', ' ', $m[1]),
                'level'     => $m[2],
            ];
        }

        return null;
    }

    protected function matchesBlock(array $block, array $filter): bool
    {
        if (!empty($filter['levels']) && !in_array($block['level'], $filter['levels'], true)) {
            return false;
        }

        if ($filter['date_from'] || $filter['date_to']) {
            $ts = $this->parseDate($block['timestamp']);
            if ($ts) {
                if ($filter['date_from'] && $ts < $filter['date_from']) {
                    return false;
                }
                if ($filter['date_to'] && $ts > $filter['date_to']) {
                    return false;
                }
            }
        }

        if (!empty($filter['keywords'])) {
            $haystack = implode("\n", $block['lines']);
            foreach ($filter['keywords'] as $keyword) {
                if (stripos($haystack, $keyword) === false) {
                    return false; // all keywords must be present
                }
            }
        }

        return true;
    }

    protected function formatEntry(array $block): array
    {
        $raw = $this->redact(implode("\n", $block['lines']));
        if (strlen($raw) > $this->maxBlockLen) {
            $raw = substr($raw, 0, $this->maxBlockLen) . '…';
        }

        $message = $this->redact($block['lines'][0]);
        // Drop the "[timestamp] env.LEVEL:" prefix for the short message.
        $message = preg_replace('/^\[[^\]]+\]\s+[^\s.]+\.[A-Z]+:\s?/', '', $message);
        $message = trim(preg_replace('/\s+/', ' ', $message));
        if (strlen($message) > $this->maxMessageLen) {
            $message = substr($message, 0, $this->maxMessageLen) . '…';
        }

        return [
            'offset'    => $block['offset'],
            'timestamp' => $block['timestamp'],
            'level'     => $block['level'],
            'message'   => $message,
            'raw'       => $raw,
        ];
    }

    /**
     * @param resource $fh
     */
    protected function finish($fh, array $entries, int $nextOffset, bool $eof, int $size, int $bytesRead): array
    {
        fclose($fh);

        usort($entries, function ($a, $b) {
            return strcmp($b['timestamp'], $a['timestamp']);
        });

        return [
            'entries'       => $entries,
            'next_offset'   => $nextOffset,
            'eof'           => $eof,
            'file_size'     => $size,
            'scanned_bytes' => $bytesRead,
        ];
    }

    protected function emptyResult(int $size, bool $eof, int $nextOffset): array
    {
        return [
            'entries'       => [],
            'next_offset'   => $nextOffset,
            'eof'           => $eof,
            'file_size'     => $size,
            'scanned_bytes' => 0,
        ];
    }

    /**
     * Conservatively redact likely PII / secrets, keeping technical content.
     */
    protected function redact(string $line): string
    {
        if (!$this->redactEnabled) {
            return $line;
        }

        $line = preg_replace('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', '[email]', $line);
        $line = preg_replace('/(bearer\s+)[A-Za-z0-9._\-]+/i', '$1[token]', $line);
        $line = preg_replace(
            '/((?:password|api[_-]?key|secret|token|authorization)["\']?\s*[:=]\s*["\']?)[^\s"\',}]+/i',
            '$1[redacted]',
            $line
        );
        $line = preg_replace('/\d{9,}/', '[number]', $line);

        return $line === null ? '' : $line;
    }

    protected function parseDate($value): ?Carbon
    {
        if (!$value) {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Resolve a user-supplied file name to a safe path inside the logs dir.
     */
    protected function resolvePath(string $fileName): ?string
    {
        $name = basename($fileName); // strip any path components
        if ($name === '' || substr($name, -4) !== '.log') {
            return null;
        }

        $path = $this->logDir . DIRECTORY_SEPARATOR . $name;
        $real = realpath($path);
        $base = realpath($this->logDir);

        if ($real === false || $base === false || strpos($real, $base) !== 0) {
            return null;
        }

        return $real;
    }

    protected function humanBytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $i = 0;
        $val = $bytes;
        while ($val >= 1024 && $i < count($units) - 1) {
            $val /= 1024;
            $i++;
        }

        return round($val, 1) . ' ' . $units[$i];
    }

    /**
     * Read the package config when running inside Laravel; empty otherwise so
     * the service stays usable (and testable) as a plain PHP class.
     */
    protected function laravelConfig(): array
    {
        if (function_exists('config') && function_exists('app')) {
            try {
                return (array) config('ai-log-search', []);
            } catch (\Throwable $e) {
                return [];
            }
        }

        return [];
    }
}
