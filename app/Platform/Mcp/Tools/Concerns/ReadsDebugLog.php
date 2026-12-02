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

    private const int MAX_RESULT_BYTES = 1024 * 1024;

    private const int MAX_LINES = 5000;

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

            if ($offset > 0) {
                if (fseek($handle, $offset - 1) !== 0) {
                    $result['error'] = 'Could not seek to the recent log window.';

                    return $result;
                }

                if (fgetc($handle) !== "\n" && $remaining > 0) {
                    $partial = fgets($handle, $remaining + 1);
                    $remaining -= $partial === false ? 0 : strlen($partial);
                }
            }

            while ($remaining > 0 && ($line = fgets($handle, $remaining + 1)) !== false) {
                $remaining -= strlen($line);

                if ($normalizedFilter !== '' && ! str_contains($line, $normalizedFilter)) {
                    continue;
                }

                $totalMatched++;
                $line = mb_scrub(rtrim($line), 'UTF-8');

                if (strlen($line) > self::MAX_RESULT_BYTES) {
                    $line = mb_strcut($line, 0, self::MAX_RESULT_BYTES, 'UTF-8');
                    $result['truncated'] = true;
                }

                $recent->enqueue($line);
                $retainedBytes += strlen($line);

                while ($recent->count() > $limit || $retainedBytes > self::MAX_RESULT_BYTES) {
                    $retainedBytes -= strlen($recent->dequeue());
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

    /**
     * @return array<string, Type>
     */
    protected function debugLogInputSchema(JsonSchema $schema): array
    {
        return [
            'filter' => $schema->string()
                ->max(256)
                ->description('Optional string filter for log lines. Defaults to "mcp.tool_execution". Provide an empty string to disable filtering within the recent log window.'),
            'lines' => $schema->integer()
                ->min(1)
                ->max(5000)
                ->description('Maximum number of matching log lines to return in chronological order. Defaults to 500.'),
            'all' => $schema->boolean()
                ->description('When true, request up to 5000 matching lines within the scan and response byte limits.'),
        ];
    }

    /**
     * @return array<string, Type>
     */
    protected function debugLogOutputSchema(JsonSchema $schema): array
    {
        return [
            'lines' => $schema->array()->items($schema->string())->required()->description('Matching log lines in chronological order (most recent entry is last).'),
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
