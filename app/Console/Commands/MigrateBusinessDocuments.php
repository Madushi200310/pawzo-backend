<?php

namespace App\Console\Commands;

use App\Models\BusinessDocument;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Throwable;

class MigrateBusinessDocuments extends Command
{
    protected $signature = 'business-documents:migrate-private {--execute : Copy and remove verified public files}';
    protected $description = 'Safely migrate business documents from public to private storage';

    public function handle(): int
    {
        $public = Storage::disk('public');
        $private = Storage::disk('local');
        $execute = (bool) $this->option('execute');
        $ready = $missing = $conflicts = $unsafe = $orphans = 0;
        $referenced = [];
        $copies = [];
        $this->info($execute ? 'Execute mode' : 'Dry-run mode: no files will be changed');

        try {
            foreach (BusinessDocument::query()->select(['id', 'file_path'])->cursor() as $document) {
                $path = $document->file_path;
                if (! is_string($path) || ! preg_match('~\Abusiness_documents/[^\\\\\x00-\x1f\x7f]+\z~D', $path) || array_intersect(explode('/', $path), ['', '.', '..'])) {
                    $unsafe++;
                    $this->error("Unsafe path for document #{$document->id}");
                    continue;
                }
                if ($this->hasSymlink($public, $path) || $this->hasSymlink($private, $path)) {
                    $unsafe++;
                    $this->error("Unsafe path for document #{$document->id}");
                    continue;
                }
                $referenced[$path] = true;
                $source = $public->exists($path);
                $destination = $private->exists($path);
                if (! $source && ! $destination) {
                    $missing++;
                    $this->error("Missing file for document #{$document->id}");
                } elseif ($source && $destination && ! $this->matches($public, $private, $path)) {
                    $conflicts++;
                    $this->error("Conflicting file for document #{$document->id}");
                } elseif ($source) {
                    $ready++;
                    $copies[$path] = true;
                }
            }

            foreach ($public->allFiles('business_documents') as $path) {
                if (! isset($referenced[$path])) $orphans++;
            }
            $this->line("Ready: {$ready}; missing: {$missing}; conflicts: {$conflicts}; unsafe: {$unsafe}; orphaned public files: {$orphans}");
            if ($missing || $conflicts || $unsafe) return self::FAILURE;
            if (! $execute) return self::SUCCESS;

            foreach (array_keys($copies) as $path) {
                if (! $private->exists($path)) {
                    $stream = $public->readStream($path);
                    if (! is_resource($stream)) throw new \RuntimeException('Unable to read a source file.');
                    try {
                        $destinationPath = $private->path($path);
                        $directory = dirname($destinationPath);
                        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) throw new \RuntimeException('Unable to create destination directory.');
                        $output = @fopen($destinationPath, 'xb');
                        if (! is_resource($output)) throw new \RuntimeException('Unable to create destination without overwriting.');
                        try {
                            if (stream_copy_to_stream($stream, $output) === false) throw new \RuntimeException('Unable to copy a file.');
                        } finally {
                            fclose($output);
                        }
                    } finally {
                        fclose($stream);
                    }
                }
                if (! $this->matches($public, $private, $path)) throw new \RuntimeException('A copied file could not be verified.');
            }
            // Verify every copy again before removing any public file.
            foreach (array_keys($copies) as $path) {
                if (! $this->matches($public, $private, $path)) throw new \RuntimeException('A file changed before cleanup.');
            }
            foreach (array_keys($copies) as $path) {
                if (! $this->matches($public, $private, $path) || ! $public->delete($path)) throw new \RuntimeException('Public file cleanup failed.');
            }
            $this->info('Migration completed.');
            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('Migration could not complete safely. Check database and storage access.');
            return self::FAILURE;
        }
    }

    private function matches($source, $destination, string $path): bool
    {
        if (! $source->exists($path) || ! $destination->exists($path) || $source->size($path) !== $destination->size($path)) return false;
        return hash_equals($this->digest($source, $path), $this->digest($destination, $path));
    }

    private function digest($disk, string $path): string
    {
        $stream = $disk->readStream($path);
        if (! is_resource($stream)) throw new \RuntimeException('Unable to read a file.');
        try {
            $hash = hash_init('sha256');
            hash_update_stream($hash, $stream);
            return hash_final($hash);
        } finally {
            fclose($stream);
        }
    }

    private function hasSymlink($disk, string $path): bool
    {
        $current = rtrim($disk->path(''), '/\\');
        foreach (explode('/', $path) as $part) {
            $current .= DIRECTORY_SEPARATOR.$part;
            if (is_link($current)) return true;
        }
        return false;
    }
}
