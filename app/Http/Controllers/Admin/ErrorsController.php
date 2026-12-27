<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Routing\Controller as BaseController;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ErrorsController extends BaseController
{
    /** how much of the log the page shows */
    private const MAX_BYTES = 1048576;

    public function index(): View
    {
        return view('admin.errors', $this->parseErrorLog());
    }

    public function export(): BinaryFileResponse | RedirectResponse
    {
        $path = $this->logFilePath();

        if ($path === null) {
            return redirect()->route('admin.errors');
        }

        return response()->download($path, 'xgproyect.log', ['Content-Type' => 'text/plain']);
    }

    public function deleteAll(): RedirectResponse
    {
        File::delete($this->logFiles());

        return redirect()->route('admin.errors');
    }

    /**
     * @return array{errorsList: array<array{error_message: string, errors: list<string>, count: int}>, totalErrors: int}
     */
    private function parseErrorLog(): array
    {
        $path = $this->logFilePath();

        if ($path === null) {
            return ['errorsList' => [], 'totalErrors' => 0];
        }

        /** @var Collection<string, array{error_message: string, errors: list<string>, count: int}> $grouped */
        $grouped = collect(preg_split('/\n(?=\[\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\])/', trim(self::tail($path))) ?: [])
            ->filter()
            ->map(function (string $entry): array {
                $lines = array_values(array_filter(explode(PHP_EOL, $entry)));
                $message = (string) preg_replace('/^\[\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\] /', '', array_shift($lines) ?? '');
                $trace = collect($lines)
                    ->reject(fn (string $l) => trim($l) === '[stacktrace]')
                    ->values()
                    ->all();

                return ['message' => $message, 'trace' => $trace];
            })
            ->groupBy(fn (array $e) => md5((string) $e['message']))
            ->map(fn (Collection $group): array => [
                'error_message' => (string) ($group->last()['message'] ?? ''),
                'errors' => (array) ($group->last()['trace'] ?? []),
                'count' => $group->count(),
            ])
            ->sortByDesc('count')
            ->values();

        return [
            'errorsList' => $grouped->all(),
            'totalErrors' => array_sum(array_column($grouped->all(), 'count')),
        ];
    }

    /**
     * The error log of this universe (each universe writes its own).
     */
    /**
     * The newest part of the log: a big one read whole was more than PHP
     * may use, and the page to look at the errors was one itself.
     */
    private static function tail(string $path): string
    {
        $size = (int) filesize($path);

        if ($size <= self::MAX_BYTES) {
            return File::get($path);
        }

        $end = (string) file_get_contents($path, false, null, $size - self::MAX_BYTES);
        // from the first whole entry on
        $first = preg_match('/^\[\d{4}-\d{2}-\d{2} /m', $end, $match, PREG_OFFSET_CAPTURE) === 1 ? $match[0][1] : 0;

        return substr($end, $first);
    }

    private function logFilePath(): ?string
    {
        $files = $this->logFiles();

        return $files === [] ? null : $files[0];
    }

    /**
     * The log files of this universe, the newest first: one file
     * (LOG_CHANNEL=single) or one a day (daily: xgproyect-2026-10-19.log).
     *
     * @return list<string>
     */
    private function logFiles(): array
    {
        $files = [];

        foreach (['single', 'daily'] as $channel) {
            $configured = config('logging.channels.' . $channel . '.path');
            $path = is_string($configured) && $configured !== '' ? $configured : storage_path('logs/xgproyect.log');
            $extension = pathinfo($path, PATHINFO_EXTENSION);
            $base = substr($path, 0, -strlen('.' . $extension));
            $files = array_merge($files, File::exists($path) ? [$path] : [], File::glob($base . '-[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9].' . $extension));
        }

        $files = array_values(array_unique($files));
        usort($files, static fn (string $one, string $other): int => File::lastModified($other) <=> File::lastModified($one));

        return $files;
    }
}
