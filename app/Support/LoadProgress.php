<?php

namespace App\Support;

use Closure;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class LoadProgress
{
    public static function stream(array $steps, string $sending, Closure $load): StreamedResponse
    {
        return response()->stream(function () use ($steps, $sending, $load) {
            $total = count($steps) + 1;
            $completed = 0;
            $progress = static function (int $completed, string $status) use ($total) {
                self::write(['type' => 'progress', 'completed' => $completed, 'total' => $total, 'status' => $status]);
            };

            try {
                $progress($completed, $steps[0]);
                $data = $load(static function () use (&$completed, $steps, $progress) {
                    $completed++;
                    $progress($completed, $steps[$completed]);
                });
                $result = json_encode(['type' => 'result', 'data' => $data], JSON_THROW_ON_ERROR);
                self::write([
                    'type' => 'progress',
                    'completed' => $total - 1,
                    'total' => $total,
                    'status' => $sending,
                    'bytes' => strlen($result) + 1,
                ]);
                self::writeLine($result);
            } catch (Throwable $error) {
                report($error);
                self::write(['type' => 'error', 'message' => 'Unable to finish loading voter data.']);
            }
        }, 200, [
            'Content-Type' => 'application/x-ndjson; charset=UTF-8',
            'Cache-Control' => 'private, no-store, no-transform',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    private static function write(array $event): void
    {
        self::writeLine(json_encode($event, JSON_THROW_ON_ERROR));
    }

    private static function writeLine(string $line): void
    {
        echo $line . "\n";
        if (ob_get_level() > 0) {
            @ob_flush();
        }
        flush();
    }
}
