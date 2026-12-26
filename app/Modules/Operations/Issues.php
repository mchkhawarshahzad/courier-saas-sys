<?php

namespace App\Modules\Operations;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Faults and slow queries, one row for each kind. Only what helps to find the cause is
 * kept: the place in the code, never what a person typed, a value of a query or a key.
 */
class Issues
{
    private bool $busy = false;

    public function error(Throwable $e): void
    {
        [$file, $line] = $this->place($e);
        $frames = [];

        foreach (array_slice($e->getTrace(), 0, 25) as $frame) {
            // Without arguments: they hold data.
            $frames[] = $this->relative($frame['file'] ?? '')
                .(isset($frame['line']) ? ":{$frame['line']}" : '').' '.($frame['class'] ?? '').($frame['type'] ?? '').$frame['function'].'()';
        }

        $this->record('error', class_basename($e).': '.self::words($e), "{$file}:{$line}", $e::class."|{$file}:{$line}", 'In '.$this->doing()."\n".implode("\n", $frames));
    }

    public function query(QueryExecuted $query): void
    {
        $limit = (int) config(app()->runningInConsole() ? 'monitoring.slow_query_background' : 'monitoring.slow_query');

        if ($this->busy || $query->time < $limit) {
            return;
        }

        $sql = self::shape($query->sql);
        $this->record('query', mb_substr($sql, 0, 500), $this->doing(), $sql, $sql, (int) $query->time);
    }

    /** The message with everything taken out that may be about a person. */
    public static function words(Throwable $e): string
    {
        if ($e instanceof QueryException) {
            return "SQLSTATE {$e->getCode()} in ".mb_substr(self::shape($e->getSql()), 0, 300);
        }

        $text = preg_replace([
            '/([\'"`“‘])(?:(?!\1).)*[\'"`”’]/su', '/[^\s@]+@[^\s@]+/u', '~\b\w+://\S+~u', '/\b[A-Za-z0-9_\-]{24,}\b/', '/\+?\d[\d ()\/.-]{4,}\d/', '/\d+/',
        ], ['…', '…', '…', '…', '…', 'n'], $e->getMessage());

        return mb_substr(trim((string) $text), 0, 300);
    }

    /** One query, whatever it was asked with. */
    private static function shape(string $sql): string
    {
        $sql = preg_replace(['/\'(?:[^\'\\\\]|\\\\.)*\'/s', '/\b\d+(\.\d+)?\b/', '/\(\s*\?(?:\s*,\s*\?)+\s*\)/', '/(\(\?…?\))(?:\s*,\s*\(\?…?\))+/', '/\s+/'], ['?', '?', '(?…)', '$1', ' '], $sql);

        return mb_substr(trim((string) $sql), 0, 5000);
    }

    private function record(string $kind, string $title, string $place, string $key, string $details, ?int $ms = null): void
    {
        if ($this->busy) {
            return;
        }

        $this->busy = true;

        try {
            $now = now();
            DB::table('system_issues')->upsert([[
                'fingerprint' => sha1("{$kind}|{$key}"), 'kind' => $kind, 'title' => mb_substr($title, 0, 500), 'place' => mb_substr($place, 0, 255), 'details' => mb_substr($details, 0, 8000),
                'times' => 1, 'worst_ms' => $ms, 'first_at' => $now, 'last_at' => $now,
            ]], ['fingerprint'], [
                'times' => DB::raw('times + 1'), 'last_at' => $now, 'worst_ms' => DB::raw('GREATEST(COALESCE(worst_ms, 0), COALESCE(VALUES(worst_ms), 0))'),
                // One that was solved and is back is news again.
                'told_at' => DB::raw('IF(solved_at IS NULL, told_at, NULL)'), 'solved_at' => null,
            ]);
        } catch (Throwable $e) {
            // The database may be what is broken. The log still has the first fault.
            Log::warning('A fault could not be written down: '.$e::class);
        } finally {
            $this->busy = false;
        }
    }

    /** @return array{0: string, 1: int} the last place in our own code */
    private function place(Throwable $e): array
    {
        foreach ([['file' => $e->getFile(), 'line' => $e->getLine()], ...$e->getTrace()] as $frame) {
            $file = $this->relative($frame['file'] ?? '');

            if (preg_match('~^(app|resources|routes|database|config)/~', $file)) {
                return [$file, (int) ($frame['line'] ?? 0)];
            }
        }

        return [$this->relative($e->getFile()), $e->getLine()];
    }

    private function relative(string $file): string
    {
        return str_replace(base_path().'/', '', $file);
    }

    private function doing(): string
    {
        return app()->runningInConsole() && ! app()->runningUnitTests() ? 'background' : request()->method().' '.(request()->route()?->getName() ?? request()->route()?->uri() ?? 'unknown page');
    }
}
