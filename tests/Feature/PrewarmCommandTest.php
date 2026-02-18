<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Tests\Stubs\User;

beforeEach(function (): void {
    $fixturesPath = realpath(__DIR__.'/../Fixtures');
    Config::set('model-cache.prewarm_paths', [$fixturesPath !== false ? $fixturesPath : 'tests/Fixtures']);
});

it('exits successfully when no warmup expressions are found in default app path', function (): void {
    Config::set('model-cache.prewarm_paths', ['app']);
    $exitCode = Artisan::call('model-cache:prewarm');
    expect($exitCode)->toBe(0);
    expect(Artisan::output())->toContain('No ->warmup() chains found');
});

it('finds and runs warmup expressions from scanned paths', function (): void {
    User::query()->create(['name' => 'Prewarm', 'score' => 1, 'active' => true]);

    $exitCode = Artisan::call('model-cache:prewarm');

    expect($exitCode)->toBe(0);
    $output = Artisan::output();
    expect($output)->toContain('expression');
    expect($output)->toContain('Prewarmed');
    expect($output)->toContain('Failed');
});

it('lists expressions without running them when using dry-run', function (): void {
    $exitCode = Artisan::call('model-cache:prewarm', ['--dry-run' => true]);
    expect($exitCode)->toBe(0);
    $output = Artisan::output();
    expect($output)->toContain('warmup');
    expect($output)->toContain('User::query()');
});
