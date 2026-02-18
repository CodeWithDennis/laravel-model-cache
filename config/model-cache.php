<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Paths to scan for ->warmup() query chains
    |--------------------------------------------------------------------------
    |
    | Directory paths (relative to base_path()) that model-cache:prewarm will
    | scan for PHP files containing ->warmup()->get() (or similar) chains.
    | The command runs each found expression to fill the cache.
    |
    */
    'prewarm_paths' => ['app', 'routes'],
];
