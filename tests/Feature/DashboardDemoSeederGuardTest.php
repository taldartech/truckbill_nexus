<?php

declare(strict_types=1);

use Database\Seeders\LocalDemoWorkspaceSeeder;
use Illuminate\Support\Facades\File;

test('local demo workspace seeder is blocked outside local and testing', function () {
    $this->app['env'] = 'production';

    expect(fn () => (new LocalDemoWorkspaceSeeder)->run())
        ->toThrow(RuntimeException::class, 'LocalDemoWorkspaceSeeder refused: environment is not local/testing.');
});

test('dashboard demo seeders from pr 27 are not present', function () {
    expect(File::exists(database_path('seeders/DemoTwoMonthDashboardSeeder.php')))->toBeFalse()
        ->and(File::glob(database_path('seeders/Demo/*.php')))->toBe([]);
});

test('database seeder never invokes the local demo workspace seeder', function () {
    $source = File::get(database_path('seeders/DatabaseSeeder.php'));

    expect($source)->toContain('never invoked here')
        ->and($source)->not->toContain('->call(LocalDemoWorkspaceSeeder::class)');
});
