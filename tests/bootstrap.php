<?php

use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Facade, Gate, Route, View};
use Seat\Web\Models\User;
use SeatPlugins\ConnectorServices\ServiceProvider;

require getenv('TEST_AUTOLOAD') ?: __DIR__.'/../vendor/autoload.php';

$base = sys_get_temp_dir().'/connectors-'.bin2hex(random_bytes(6));
mkdir($base.'/layouts', 0700, true);
file_put_contents($base.'/layouts/app.blade.php', "@stack('head') @yield('page_header') @yield('content') @stack('javascript')");
$app = new Application($base);
$app->instance('config', new Repository([
    'app' => ['key' => random_bytes(32), 'cipher' => 'AES-256-CBC', 'locale' => 'en', 'fallback_locale' => 'en'],
    'cache' => ['default' => 'array', 'stores' => ['array' => ['driver' => 'array'], 'redis' => ['driver' => 'array']]],
    'session' => ['driver' => 'array', 'path' => '/', 'domain' => null, 'secure' => true],
    'auth' => ['defaults' => ['guard' => 'web'], 'guards' => ['web' => ['driver' => 'session', 'provider' => 'users']],
        'providers' => ['users' => ['driver' => 'eloquent', 'model' => User::class]]],
    'database' => ['default' => 'sqlite', 'connections' => ['sqlite' => [
        'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
    ]]],
    'view' => ['paths' => [$base], 'compiled' => $base],
    'logging' => ['default' => 'null', 'channels' => ['null' => ['driver' => 'monolog', 'handler' => Monolog\Handler\NullHandler::class]]],
]));
Facade::setFacadeApplication($app);
$app->instance('request', Request::create('https://seat.example/'));
foreach ([
    Illuminate\Filesystem\FilesystemServiceProvider::class,
    Illuminate\Encryption\EncryptionServiceProvider::class,
    Illuminate\Foundation\Providers\FoundationServiceProvider::class,
    Illuminate\Database\DatabaseServiceProvider::class,
    Illuminate\Hashing\HashServiceProvider::class,
    Illuminate\Cookie\CookieServiceProvider::class,
    Illuminate\Auth\AuthServiceProvider::class,
    Illuminate\Cache\CacheServiceProvider::class,
    Illuminate\Session\SessionServiceProvider::class,
    Illuminate\Translation\TranslationServiceProvider::class,
    Illuminate\Validation\ValidationServiceProvider::class,
    Illuminate\View\ViewServiceProvider::class,
    ServiceProvider::class,
] as $provider) {
    $app->register($provider);
}
$app->boot();
$web = dirname((new ReflectionClass(User::class))->getFileName(), 2);
View::addNamespace('web', [$base, $web.'/resources/views']);
Gate::define('global.superuser', Seat\Web\Acl\Policies\GlobalPolicy::class.'@superuser');
Route::get('/roles', fn () => '')->name('seatcore::configuration.access.roles');
Route::getRoutes()->refreshNameLookups();
app('session')->start();
request()->setLaravelSession(app('session.store'));
foreach ([
    'users' => 'id integer primary key, name text, main_character_id integer, active integer, admin integer, created_at text, updated_at text',
    'character_infos' => 'character_id integer primary key, name text',
    'character_affiliations' => 'character_id integer primary key, corporation_id integer',
    'corporation_infos' => 'corporation_id integer primary key, ticker text',
    'roles' => 'id integer primary key, title text',
    'permissions' => 'id integer primary key, title text',
    'permission_role' => 'permission_id integer, role_id integer, "not" integer, filters text',
    'role_user' => 'role_id integer, user_id integer',
    'squads' => 'id integer primary key, name text',
    'squad_member' => 'squad_id integer, user_id integer',
] as $table => $fields) {
    DB::statement("CREATE TABLE $table ($fields)");
}
$migration = require glob(__DIR__.'/../database/migrations/*.php')[0];
$migration->up();
$nameMigration = require glob(__DIR__.'/../database/migrations/*.php')[1];
$nameMigration->up();
$roleMigration = require glob(__DIR__.'/../database/migrations/*.php')[2];
$roleMigration->up();
$controlsMigration = require glob(__DIR__.'/../database/migrations/*.php')[3];
$controlsMigration->up();
$automaticMigration = require glob(__DIR__.'/../database/migrations/*.php')[4];
$automaticMigration->up();
register_shutdown_function(static fn () => app('files')->deleteDirectory($base));
