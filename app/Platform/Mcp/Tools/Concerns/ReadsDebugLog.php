<?php

declare(strict_types=1);

namespace App\Platform\Mcp\Tools\Concerns;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\File;
use SplQueue;

trait ReadsDebugLog
{
    private const int MAX_SCAN_BYTES = 8 * 1024 * 1024;

    private const int MAX_RESULT_BYTES = 256 * 1024;

    private const int MAX_LINES = 1000;

    private const int MAX_LINE_BYTES = 64 * 1024;

    /** @return array{lines: list<string>, total_matched: int, log_path: string, filter: string, all: bool, scan_truncated: bool, truncated: bool, error?: string} */
    protected function readFilteredDebugLog(string $filter, int $lines, bool $all = false): array
    {
        $logPath = (string) config('logging.channels.single.path', storage_path('logs/laravel.log'));
        $normalizedFilter = trim($filter);
        $result = [
            'lines' => [],
            'total_matched' => 0,
            'log_path' => $logPath,
            'filter' => $normalizedFilter,
            'all' => $all,
            'scan_truncated' => false,
            'truncated' => false,
        ];

        if (! File::exists($logPath)) {
            return $result;
        }

        $handle = fopen($logPath, 'rb');

        if ($handle === false) {
            $result['error'] = 'Could not open log file (check file permissions).';

            return $result;
        }

        $limit = $all ? self::MAX_LINES : min(self::MAX_LINES, max(1, $lines));
        /** @var SplQueue<string> $recent */
        $recent = new SplQueue;
        $retainedBytes = 0;
        $totalMatched = 0;

        try {
            $stat = fstat($handle);

            if ($stat === false) {
                $result['error'] = 'Could not determine log file size.';

                return $result;
            }

            $offset = max(0, $stat['size'] - self::MAX_SCAN_BYTES);
            $remaining = $stat['size'] - $offset;
            $result['scan_truncated'] = $offset > 0;

            $discard = false;

            if ($offset > 0) {
                if (fseek($handle, $offset - 1) !== 0) {
                    $result['error'] = 'Could not seek to the recent log window.';

                    return $result;
                }

                $discard = fgetc($handle) !== "\n";
            }

            while ($remaining > 0 && ($line = fgets($handle, min($remaining, self::MAX_LINE_BYTES) + 1)) !== false) {
                $remaining -= strlen($line);

                if (! str_ends_with($line, "\n")) {
                    $discard = true;
                    $result['truncated'] = true;

                    continue;
                }

                if ($discard) {
                    $discard = false;

                    continue;
                }

                $line = $this->safeDebugLogLine($line);

                if ($line === null || ($normalizedFilter !== '' && ! str_contains($line, $normalizedFilter))) {
                    continue;
                }

                $totalMatched++;
                $recent->enqueue($line);
                $retainedBytes += strlen($line) + 1;

                while ($recent->count() > $limit || $retainedBytes > self::MAX_RESULT_BYTES) {
                    $retainedBytes -= strlen($recent->dequeue()) + 1;
                    $result['truncated'] = true;
                }
            }
        } finally {
            fclose($handle);
        }

        $result['lines'] = iterator_to_array($recent, false);
        $result['total_matched'] = $totalMatched;
        $result['truncated'] = $result['truncated'] || $result['scan_truncated'];
        $result['all'] = $all && ! $result['truncated'];

        return $result;
    }

    private function safeDebugLogLine(string $line): ?string
    {
        if (preg_match('/\A(\[\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\] [a-zA-Z0-9_-]{1,32}\.(?:DEBUG|INFO|NOTICE|WARNING|ERROR|CRITICAL|ALERT|EMERGENCY): )(mcp\.tool_execution\.(?:start|blocked|complete|failed)|mcp\.image_upload: (?:start|complete))(?=\s|$)(.*)\z/sD', rtrim($line), $matches) !== 1) {
            return null;
        }

        $safe = [];
        $context = json_decode(trim($matches[3]), true, 16);

        if (is_array($context)) {
            foreach (['duration_ms', 'attachments_count'] as $key) {
                if (isset($context[$key]) && is_int($context[$key]) && $context[$key] >= 0) {
                    $safe[$key] = $context[$key];
                }
            }

            if (isset($context['streaming']) && is_bool($context['streaming'])) {
                $safe['streaming'] = $context['streaming'];
            }

            if (isset($context['server']) && in_array($context['server'], ['admin', 'member'], true)) {
                $safe['server'] = $context['server'];
            }
        }

        return $matches[1].$matches[2].($safe === [] ? '' : ' '.json_encode($safe, JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, Type>
     */
    protected function debugLogInputSchema(JsonSchema $schema): array
    {
        return [
            'filter' => $schema->string()
                ->max(256)
                ->description('Optional filter for sanitized MCP diagnostic lines. Defaults to "mcp.tool_execution". Provide an empty string to include all supported diagnostic events.'),
            'lines' => $schema->integer()
                ->min(1)
                ->max(1000)
                ->description('Maximum number of matching log lines to return in chronological order. Defaults to 500.'),
            'all' => $schema->boolean()
                ->description('When true, request up to 1000 matching lines within the scan and response byte limits.'),
        ];
    }

    /**
     * @return array<string, Type>
     */
    protected function debugLogOutputSchema(JsonSchema $schema): array
    {
        return [
            'lines' => $schema->array()->items($schema->string())->required()->description('Sanitized MCP diagnostic lines in chronological order (most recent entry is last).'),
            'total_matched' => $schema->integer()->required()->description('Number of matching lines in the scanned window before output truncation.'),
            'log_path' => $schema->string()->required()->description('Absolute path of the log file that was read.'),
            'filter' => $schema->string()->required()->description('Filter string that was applied. Empty string means no filtering.'),
            'all' => $schema->boolean()->required()->description('Whether all matching lines were returned without truncation.'),
            'scan_truncated' => $schema->boolean()->required()->description('Whether the scan was limited to the latest 8 MiB of the log.'),
            'truncated' => $schema->boolean()->required()->description('Whether scan or response limits omitted matching lines or bytes.'),
            'error' => $schema->string()->description('Present when the log could not be read.'),
        ];
    }
}
