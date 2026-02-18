<?php

declare(strict_types=1);

namespace CodeWithDennis\LaravelModelCache\Console;

use CodeWithDennis\LaravelModelCache\Support\WarmupExpressionFinder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * Discovers ->warmup() query chains in the codebase and runs them to fill the cache.
 */
class PrewarmCacheCommand extends Command
{
    protected $signature = 'model-cache:prewarm
                            {--path=* : Additional paths to scan (relative to base path)}
                            {--dry-run : List found expressions without running them}';

    protected $description = 'Discover and run all ->warmup() query chains to fill the cache';

    private const EXPRESSION_MAX_LENGTH = 72;

    public function __construct(
        private WarmupExpressionFinder $finder
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $this->newLine();
        $this->components->info('Model cache prewarm');
        $this->newLine();

        // Resolve and show which paths we scan
        $paths = $this->resolveScanPaths();
        $this->components->task('Scanning paths', fn () => true);
        $this->line('  <fg=gray>'.implode(', ', array_map('basename', $paths)).'</>');
        $this->newLine();

        $expressionsByFile = $this->collectExpressions($paths);

        if ($expressionsByFile === []) {
            $this->components->warn('No ->warmup() chains found in the scanned paths.');
            $this->newLine();

            return self::SUCCESS;
        }

        $total = (int) array_sum(array_map('count', $expressionsByFile));
        $fileCount = count($expressionsByFile);
        $this->components->twoColumnDetail('Found', "{$total} expression(s) in {$fileCount} file(s)");
        $this->newLine();

        if ($this->option('dry-run')) {
            $this->listExpressions($expressionsByFile, $this->getLaravel()->basePath());

            return self::SUCCESS;
        }

        return $this->runExpressions($expressionsByFile, $total);
    }

    /**
     * @param  array<string, list<array{expression: string, startPos: int, endPos: int}>>  $expressionsByFile
     */
    private function runExpressions(array $expressionsByFile, int $total): int
    {
        $base = $this->getLaravel()->basePath();
        $prewarmed = [];
        $skipped = [];
        $failed = [];

        $this->line('  <fg=gray>Running '.$total.' expression(s)…</>');
        $this->newLine();

        foreach ($expressionsByFile as $file => $items) {
            $relativePath = $this->relativePath($file, $base);
            $source = @file_get_contents($file);
            if ($source === false) {
                foreach ($items as $item) {
                    $failed[] = [
                        'file' => $relativePath,
                        'expression' => $this->shorten($item['expression'], self::EXPRESSION_MAX_LENGTH),
                        'error' => 'Could not read file',
                    ];
                }

                continue;
            }
            $context = $this->finder->getNamespaceAndUses($source);

            foreach ($items as $item) {
                $expression = $item['expression'];
                $short = $this->shorten($expression, self::EXPRESSION_MAX_LENGTH);

                try {
                    $this->executeExpression($expression, $context);
                    $prewarmed[] = ['file' => $relativePath, 'expression' => $short];
                } catch (\Throwable $e) {
                    $failed[] = [
                        'file' => $relativePath,
                        'expression' => $short,
                        'error' => $e->getMessage(),
                    ];
                }
            }
        }

        $this->printPrewarmed($prewarmed);
        $this->printSkipped($skipped);
        $this->printFailed($failed);
        $this->printSummary(count($prewarmed), count($skipped), count($failed));

        if (count($failed) > 0) {
            $this->components->error('Prewarm finished with '.count($failed).' error(s).');

            return self::FAILURE;
        }

        $this->components->info('Cache prewarm complete.');

        return self::SUCCESS;
    }

    /**
     * @param  list<array{file: string, expression: string}>  $prewarmed
     */
    private function printPrewarmed(array $prewarmed): void
    {
        if ($prewarmed === []) {
            return;
        }
        $this->components->twoColumnDetail('<fg=green;options=bold>Prewarmed</>', (string) count($prewarmed));
        foreach ($prewarmed as $item) {
            $this->line('  <fg=green>✓</> <fg=gray>'.$item['file'].'</>');
            $this->line('    '.$item['expression']);
        }
        $this->newLine();
    }

    /**
     * @param  list<array{file: string, expression: string, reason: string}>  $skipped
     */
    private function printSkipped(array $skipped): void
    {
        if ($skipped === []) {
            return;
        }
        $this->components->twoColumnDetail('<fg=yellow;options=bold>Skipped</>', (string) count($skipped).' ('.$skipped[0]['reason'].')');
        foreach ($skipped as $item) {
            $this->line('  <fg=yellow>⊘</> <fg=gray>'.$item['file'].'</>');
            $this->line('    '.$item['expression']);
        }
        $this->newLine();
    }

    /**
     * @param  list<array{file: string, expression: string, error: string}>  $failed
     */
    private function printFailed(array $failed): void
    {
        if ($failed === []) {
            return;
        }
        $this->components->twoColumnDetail('<fg=red;options=bold>Failed</>', (string) count($failed));
        foreach ($failed as $item) {
            $this->line('  <fg=red>✗</> <fg=gray>'.$item['file'].'</>');
            $this->line('    '.$item['expression']);
            $this->line('    <fg=red>'.$item['error'].'</>');
        }
        $this->newLine();
    }

    private function printSummary(int $run, int $skipped, int $failed): void
    {
        $this->line('  <fg=gray>── summary ──</>');
        $this->components->twoColumnDetail('  Prewarmed', (string) $run);
        $this->components->twoColumnDetail('  Skipped', (string) $skipped);
        $this->components->twoColumnDetail('  Failed', (string) $failed);
        $this->newLine();
    }

    private function relativePath(string $absolutePath, string $base): string
    {
        $base = rtrim(str_replace('/', DIRECTORY_SEPARATOR, $base), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;
        $path = str_replace('/', DIRECTORY_SEPARATOR, $absolutePath);
        if (str_starts_with($path, $base)) {
            return substr($path, strlen($base));
        }

        return $absolutePath;
    }

    /**
     * @param  array<string, list<array{expression: string, startPos: int, endPos: int}>>  $expressionsByFile
     */
    private function listExpressions(array $expressionsByFile, string $base = ''): void
    {
        foreach ($expressionsByFile as $file => $items) {
            $rel = $base !== '' ? $this->relativePath($file, $base) : basename($file);
            $this->line('  <comment>'.$rel.'</comment>');
            foreach ($items as $item) {
                $expr = $this->shorten($item['expression'], self::EXPRESSION_MAX_LENGTH);
                $this->line('    '.$expr);
            }
            $this->newLine();
        }
    }

    /**
     * @param  array{namespace: string|null, uses: array<string, string>}  $context
     */
    private function executeExpression(string $expression, array $context): void
    {
        // with() constraints can receive Relation (eagerLoadRelation) or Builder (nested where merge).
        // Strip the closure param type so prewarm accepts whichever Laravel passes.
        if (str_contains($expression, '->with(')) {
            $expression = preg_replace(
                '/\b(?:Builder|\\\\Illuminate\\\\Database\\\\Eloquent\\\\Relations\\\\Relation)\s+(\$\w+)\b/',
                '$1',
                $expression
            ) ?? $expression;
        }

        // Build a snippet with same namespace/use as source file so the expression resolves
        $useLines = array_map(
            function (string $alias, string $fqcn): string {
                $short = substr($fqcn, strrpos($fqcn, '\\') + 1);

                return 'use '.$fqcn.($alias !== $short ? ' as '.$alias : '').';';
            },
            array_keys($context['uses']),
            array_values($context['uses'])
        );

        $lines = [
            '<?php',
            ...($context['namespace'] !== null ? ['namespace '.$context['namespace'].';'] : []),
            ...$useLines,
            '',
            '('.trim($expression).');',
        ];
        $code = implode("\n", $lines);

        // Run in temp file so we inherit app bootstrap but use the source file's namespace/imports
        $tmp = tempnam(sys_get_temp_dir(), 'model-cache-prewarm-');
        if ($tmp === false) {
            throw new \RuntimeException('Could not create temporary file.');
        }
        $tmpFile = $tmp.'.php';
        if (file_put_contents($tmpFile, $code) === false) {
            @unlink($tmp);
            throw new \RuntimeException('Could not write temporary file.');
        }
        try {
            require $tmpFile;
        } finally {
            @unlink($tmpFile);
        }
    }

    private function shorten(string $expression, int $max = 80): string
    {
        $one = preg_replace('/\s+/', ' ', trim($expression)) ?? $expression;
        // Remove space before -> so we show ->warmup() not " ->warmup()"
        $one = preg_replace('/\s+->/', '->', $one) ?? $one;

        return strlen($one) <= $max ? $one : substr($one, 0, $max - 3).'...';
    }

    /**
     * @return list<string>
     */
    private function resolveScanPaths(): array
    {
        $base = $this->getLaravel()->basePath();
        $paths = [];

        // Config paths (relative to base) plus any --path options
        $configPaths = config('model-cache.prewarm_paths', ['app', 'routes']);
        if (is_array($configPaths)) {
            foreach ($configPaths as $p) {
                if (is_string($p)) {
                    $paths[] = str_starts_with($p, '/') ? $p : $base.DIRECTORY_SEPARATOR.$p;
                }
            }
        }

        $pathOption = $this->option('path');
        if (is_array($pathOption)) {
            foreach ($pathOption as $p) {
                if (is_string($p)) {
                    $paths[] = str_starts_with($p, '/') ? $p : $base.DIRECTORY_SEPARATOR.$p;
                }
            }
        }

        // Only include paths that exist so we don't fail on missing dirs
        /** @var list<string> */
        return array_values(array_unique(array_filter($paths, 'is_dir')));
    }

    /**
     * @param  list<string>  $paths
     * @return array<string, list<array{expression: string, startPos: int, endPos: int}>>
     */
    private function collectExpressions(array $paths): array
    {
        $results = [];

        foreach ($paths as $path) {
            foreach (File::allFiles($path) as $file) {
                $pathname = $file->getPathname();
                if (! str_ends_with($pathname, '.php')) {
                    continue;
                }

                $source = @file_get_contents($pathname);
                if ($source === false) {
                    continue;
                }

                $found = $this->finder->findInSource($source);
                if ($found !== []) {
                    $results[$pathname] = $found;
                }
            }
        }

        return $results;
    }
}
