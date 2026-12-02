<?php

namespace Klaxon\Laravel\Capture;

use ErrorException;
use Illuminate\Database\QueryException;
use Klaxon\Laravel\Support\Text;
use Throwable;

/**
 * Exception chain and its frames per protocol 2.2: from the throw site outwards, the function is the one the
 * line is in (the raw PHP trace lists the called function, hence the shift by one position).
 */
final class FrameCollector
{
    private readonly string $basePath;

    private readonly bool $caseInsensitive;

    /** @var array<string, list<string>|null> */
    private array $sources = [];

    public function __construct(
        string $basePath,
        private readonly int $maxChain = 5,
        private readonly int $maxFrames = 50,
        private readonly int $contextFrames = 10,
        private readonly int $contextLines = 5,
    ) {
        $this->basePath = rtrim(str_replace('\\', '/', $basePath), '/').'/';
        $this->caseInsensitive = DIRECTORY_SEPARATOR === '\\';
    }

    /** @return list<array<string, mixed>> */
    public function chain(Throwable $exception): array
    {
        $chain = [];
        $seen = [];

        for ($current = $exception; $current !== null && count($chain) < $this->maxChain; $current = $current->getPrevious()) {
            if (isset($seen[spl_object_id($current)])) {
                break;
            }
            $seen[spl_object_id($current)] = true;

            $chain[] = [
                'type' => self::className($current),
                'message' => Text::limit($current->getMessage(), 2048),
                'code' => $this->code($current),
                'frames' => $this->frames($current),
            ];
        }

        return $chain;
    }

    /**
     * Adds a source code excerpt (+-N lines) to the top application frames of every exception.
     *
     * @param  list<array<string, mixed>>  $chain
     * @return list<array<string, mixed>>
     */
    public function withCodeContext(array $chain): array
    {
        foreach ($chain as $i => $exception) {
            $budget = $this->contextFrames;

            foreach ($exception['frames'] as $j => $frame) {
                if ($budget <= 0) {
                    break;
                }

                if ($frame['in_app'] !== true) {
                    continue;
                }

                $budget--;
                $chain[$i]['frames'][$j]['context'] = $this->source((string) $frame['file'], (int) $frame['line']);
            }
        }

        return $chain;
    }

    public static function className(object $object): string
    {
        $class = get_class($object);

        return preg_replace('/@anonymous\x00.*$/s', '@anonymous', $class) ?? $class;
    }

    private function code(Throwable $exception): ?string
    {
        $code = $exception instanceof QueryException && is_array($exception->errorInfo) && isset($exception->errorInfo[0])
            ? $exception->errorInfo[0]
            : $exception->getCode();

        if ($code === 0 || $code === '0' || $code === '' || $code === null) {
            return null;
        }

        return Text::limit((string) $code, 64);
    }

    /** @return list<array<string, mixed>> */
    private function frames(Throwable $exception): array
    {
        $trace = $exception->getTrace();

        // ErrorException from the error handler (set_error_handler): the handler frames end with an entry "called"
        // from the error site. They are skipped so the first frame is the function where the error really happened.
        if ($exception instanceof ErrorException) {
            foreach ($trace as $index => $entry) {
                if ($index > 10) {
                    break;
                }

                if (($entry['file'] ?? null) === $exception->getFile() && ($entry['line'] ?? null) === $exception->getLine()) {
                    $trace = array_slice($trace, $index + 1);
                    break;
                }
            }
        }

        $locations = [[$exception->getFile(), $exception->getLine()]];
        foreach ($trace as $entry) {
            $locations[] = [$entry['file'] ?? null, $entry['line'] ?? null];
        }

        $frames = [];
        foreach ($locations as $index => [$file, $line]) {
            if (! is_string($file) || $file === '') {
                continue; // a call from the PHP core - it has no file or line
            }

            $function = $trace[$index] ?? null;
            [$relative, $inApp] = $this->relativePath($file);

            $frames[] = [
                'file' => $relative,
                'line' => (int) $line,
                'function' => isset($function['function']) ? Text::limit((string) $function['function'], 512) : null,
                'class' => isset($function['class']) ? Text::limit(preg_replace('/@anonymous\x00.*$/s', '@anonymous', (string) $function['class']) ?? '', 512) : null,
                'in_app' => $inApp,
                'context' => null,
            ];

            if (count($frames) >= $this->maxFrames) {
                break;
            }
        }

        return $frames;
    }

    /** @return array{0: string, 1: bool} */
    private function relativePath(string $file): array
    {
        $normalized = str_replace('\\', '/', $file);
        $inBase = $this->caseInsensitive
            ? str_starts_with(strtolower($normalized), strtolower($this->basePath))
            : str_starts_with($normalized, $this->basePath);

        if (! $inBase) {
            return [Text::utf8($normalized), false];
        }

        $relative = substr($normalized, strlen($this->basePath));

        return [Text::utf8($relative), ! str_starts_with($relative, 'vendor/')];
    }

    /** @return array{start_line: int, lines: list<string>}|null */
    private function source(string $relative, int $line): ?array
    {
        if ($line < 1) {
            return null;
        }

        $path = $this->basePath.$relative;

        if (! array_key_exists($path, $this->sources)) {
            if (count($this->sources) > 20) {
                $this->sources = [];
            }

            $lines = null;
            if (is_file($path) && (int) @filesize($path) <= 1024 * 1024) {
                $content = @file($path, FILE_IGNORE_NEW_LINES);
                $lines = is_array($content) ? $content : null;
            }
            $this->sources[$path] = $lines;
        }

        $lines = $this->sources[$path];
        if ($lines === null || $line > count($lines)) {
            return null;
        }

        $start = max(1, $line - $this->contextLines);
        $slice = array_slice($lines, $start - 1, $line - $start + $this->contextLines + 1);

        return [
            'start_line' => $start,
            'lines' => array_map(fn (string $text): string => Text::limit(rtrim($text, "\r"), 500), $slice),
        ];
    }
}
