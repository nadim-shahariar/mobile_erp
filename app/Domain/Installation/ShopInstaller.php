<?php

namespace App\Domain\Installation;

use App\Domain\Accounting\ChartOfAccounts;
use App\Models\BusinessUnit;
use App\Models\Setting;
use App\Models\StaffProfile;
use App\Models\User;
use App\Support\AuditLogger;
use App\Support\BusinessClock;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;
use Throwable;

class ShopInstaller
{
    public function connection(array $input): array
    {
        $driver = $input['driver'];
        if ($driver === 'sqlite') {
            $name = $input['database'];
            if (! preg_match('/^[A-Za-z0-9_-]{1,64}$/', $name)) {
                throw ValidationException::withMessages(['database' => 'Use letters, numbers, hyphens or underscores for the SQLite database name.']);
            }
            $path = rtrim(config('installation.sqlite_path', database_path()), '/').'/'.$name.'.sqlite';
            if (! is_file($path)) {
                if (! touch($path)) {
                    throw ValidationException::withMessages(['database' => 'The database folder is not writable.']);
                } chmod($path, 0600);
            }

            return array_replace(config('database.connections.sqlite'), ['url' => null, 'database' => $path, 'foreign_key_constraints' => true]);
        }

        return array_replace(config('database.connections.'.$driver), ['url' => null, 'host' => $input['host'], 'port' => $input['port'], 'database' => $input['database'], 'username' => $input['username'], 'password' => $input['password'] ?? '', 'unix_socket' => '']);
    }

    public function testConnection(array $input): void
    {
        try {
            $connection = $this->connection($input);
            config(['database.connections.gi_probe' => $connection]);
            DB::purge('gi_probe');
            $probe = DB::connection('gi_probe');
            $probe->getPdo();
            if (count($probe->getSchemaBuilder()->getTables()) > 0) {
                throw ValidationException::withMessages(['database' => 'Choose an empty database dedicated to this shop. Existing data will not be overwritten.']);
            }
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable) {
            throw ValidationException::withMessages(['database' => 'Could not connect. Check the database name, host, user, password and database-user permissions. Create the MySQL/MariaDB database first.']);
        } finally {
            DB::purge('gi_probe');
        }
    }

    public function install(array $database, array $shop, array $admin, ?string $logoPath, string $url): void
    {
        $state = app(InstallationState::class);
        abort_if($state->installed(), 403);
        $lock = fopen($state->path('installation.running'), 'c');
        if (! $lock || ! flock($lock, LOCK_EX | LOCK_NB)) {
            throw ValidationException::withMessages(['installation' => 'An installation is already running. Wait for it to finish.']);
        }
        $original = DB::getDefaultConnection();
        $stage = 'connecting to the database';
        try {
            abort_if($state->installed(), 403);
            $connection = $this->connection($database);
            config(['database.connections.gi_setup' => $connection]);
            DB::purge('gi_setup');
            DB::setDefaultConnection('gi_setup');
            $hasUsers = DB::getSchemaBuilder()->hasTable('users') && DB::table('users')->exists();
            if ($hasUsers) {
                $instance = DB::getSchemaBuilder()->hasTable('settings') ? DB::table('settings')->where('key', 'installation.instance')->value('value') : null;
                if (json_decode((string) $instance, true) !== $state->fingerprint()) {
                    throw ValidationException::withMessages(['installation' => 'This database already contains users. Installation cannot replace an existing shop.']);
                }
            } else {
                $stage = 'creating database tables';
                if (Artisan::call('migrate', ['--database' => 'gi_setup', '--force' => true]) !== 0) {
                    throw new \RuntimeException('Database migration failed.');
                }
                $stage = 'creating the shop and admin';
                app(PermissionRegistrar::class)->forgetCachedPermissions();
                DB::transaction(function () use ($shop, $admin, $logoPath, $state) {
                    (new PermissionSeeder)->run();
                    app(ChartOfAccounts::class)->ensure();
                    $unit = BusinessUnit::create(['code' => 'U1', 'name' => $shop['unit_name'], 'timezone' => $shop['timezone'], 'is_active' => true, 'sort_order' => 1]);
                    $owner = User::create(['name' => $admin['name'], 'email' => mb_strtolower($admin['email']), 'password' => $admin['password'], 'is_active' => true, 'locale' => 'en']);
                    $owner->forceFill(['email_verified_at' => BusinessClock::utcNow()])->save();
                    $owner->assignRole('owner');
                    $owner->businessUnits()->attach($unit->id, ['is_default' => true]);
                    StaffProfile::create(['user_id' => $owner->id, 'code' => 'EMP-00001', 'designation' => 'Shop owner', 'joined_at' => BusinessClock::today()->toDateString()]);
                    foreach (['company.name' => $shop['name'], 'company.address' => $shop['address'] ?? '', 'company.phone' => $shop['phone'] ?? '', 'company.email' => $shop['email'] ?? '', 'company.logo_path' => $logoPath ?? '', 'currency.code' => $shop['currency_code'], 'currency.symbol' => $shop['currency_symbol'], 'timezone' => $shop['timezone'], 'units.default_id' => $unit->id, 'installation.instance' => $state->fingerprint(), 'installation.completed' => true] as $key => $value) {
                        Setting::put($key, $value, explode('.', $key)[0], $owner->id);
                    }
                    AuditLogger::record('installation.completed', $owner, [], ['shop' => $shop['name'], 'product' => 'gi_gadget'], null, $unit->id, $owner);
                });
            }
            $stage = 'saving .env (the project folder must also be writable)';
            app(EnvironmentWriter::class)->write([
                'APP_NAME' => 'gi_gadget', 'APP_URL' => $url, 'APP_DEBUG' => 'false', 'DB_URL' => '', 'DB_CONNECTION' => $database['driver'], 'DB_HOST' => $database['host'] ?? '127.0.0.1', 'DB_PORT' => $database['port'] ?? '3306', 'DB_DATABASE' => $database['driver'] === 'sqlite' ? $connection['database'] : $database['database'], 'DB_USERNAME' => $database['username'] ?? '', 'DB_PASSWORD' => $database['password'] ?? '', 'DB_SOCKET' => '', 'SESSION_DRIVER' => 'file', 'CACHE_STORE' => 'file', 'QUEUE_CONNECTION' => 'sync',
            ]);
            $stage = 'clearing cached configuration';
            Artisan::call('config:clear');
            $stage = 'saving the installation lock';
            $state->complete();
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable $e) {
            // Do not log SQL bindings, credentials or the submitted admin password.
            $code = $e instanceof QueryException ? ($e->errorInfo[1] ?? $e->getCode()) : $e->getCode();
            Log::error('Shop installation failed', ['stage' => $stage, 'exception_type' => $e::class, 'error_code' => (string) $code]);
            throw ValidationException::withMessages(['installation' => 'Setup failed while '.$stage.'. Error code: '.($code ?: 'unavailable').'. Check storage/logs/laravel.log for the failed stage. Existing shop data is never replaced.']);
        } finally {
            DB::setDefaultConnection($original);
            Setting::flushMemo();
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
