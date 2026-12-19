<?php

use App\Providers\AppServiceProvider;
use Illuminate\Support\Facades\Route;

/**
 * Re-run the AppServiceProvider defaults as if the app ran in the given environment.
 */
function bootAppDefaultsAs(string $environment): void
{
    app()['env'] = $environment;

    (new AppServiceProvider(app()))->boot();
}

afterEach(function () {
    // Prohibitions are static: restore the testing defaults for the next tests.
    bootAppDefaultsAs('testing');
});

test('seeders refuse to run in production', function () {
    bootAppDefaultsAs('production');

    $this->artisan('db:seed', ['--force' => true])->assertFailed();
});

test('destructive database commands are blocked in production', function (string $command) {
    bootAppDefaultsAs('production');

    $this->artisan($command, ['--force' => true])->assertFailed();
})->with(['migrate:fresh', 'migrate:refresh', 'migrate:reset', 'migrate:rollback', 'db:wipe']);

test('seeders still run outside production', function () {
    $this->artisan('db:seed', ['--force' => true])->assertSuccessful();
});

test('requests forwarded by the https proxy are treated as secure', function () {
    Route::get('/_scheme-probe', fn () => url('/dashboard'));

    $this->get('/_scheme-probe', [
        'X-Forwarded-Proto' => 'https',
        'X-Forwarded-Host' => 'halalpass.example.com',
        'X-Forwarded-Port' => '443',
    ])->assertOk()->assertSee('https://halalpass.example.com/dashboard', false);
});

test('the health check route responds', function () {
    $this->get('/up')->assertOk();
});
