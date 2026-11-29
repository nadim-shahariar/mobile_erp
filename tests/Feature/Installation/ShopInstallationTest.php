<?php

namespace Tests\Feature\Installation;

use App\Domain\Installation\EnvironmentWriter;
use App\Domain\Installation\InstallationState;
use App\Domain\Installation\ShopInstaller;
use App\Models\Setting;
use App\Models\User;
use Dotenv\Dotenv;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ShopInstallationTest extends TestCase
{
    use RefreshDatabase;

    private string $workspace;

    protected function setUp(): void
    {
        parent::setUp();
        $this->workspace = sys_get_temp_dir().'/gi-installer-'.bin2hex(random_bytes(6));
        foreach (['', '/state', '/database', '/sessions', '/cache'] as $folder) {
            mkdir($this->workspace.$folder, 0700, true);
        }
        config(['installation.enabled' => true, 'installation.state_path' => $this->workspace.'/state', 'installation.env_path' => $this->workspace.'/.env', 'installation.sqlite_path' => $this->workspace.'/database', 'session.driver' => 'file', 'session.files' => $this->workspace.'/sessions', 'cache.stores.file.path' => $this->workspace.'/cache']);
        Setting::flushMemo();
        file_put_contents(config('installation.env_path'), 'APP_KEY="'.config('app.key').'"'.PHP_EOL.'APP_NAME="gi_gadget"'.PHP_EOL);
        app(InstallationState::class)->prepare();
    }

    protected function tearDown(): void
    {
        DB::purge('gi_probe');
        DB::purge('gi_setup');
        File::deleteDirectory($this->workspace);
        parent::tearDown();
    }

    private function unlock(): void
    {
        $this->post(route('install.unlock'), ['installation_key' => app(InstallationState::class)->token()])->assertRedirect(route('install.index'));
    }

    private function database(): void
    {
        $this->post(route('install.database'), ['driver' => 'sqlite', 'database' => 'shop_test'])->assertSessionHasNoErrors()->assertRedirect(route('install.index'));
    }

    private function steps(): void
    {
        $this->unlock();
        $this->database();
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=');
        $this->post(route('install.shop'), ['name' => 'Rental shop A', 'address' => 'Dhaka', 'phone' => '01711112222', 'email' => 'shop@example.test', 'currency_code' => 'usd', 'currency_symbol' => '$', 'timezone' => 'Asia/Dhaka', 'unit_name' => 'Main showroom', 'logo' => UploadedFile::fake()->createWithContent('shop.png', $png)])->assertSessionHasNoErrors()->assertRedirect(route('install.index'));
        $this->post(route('install.admin'), ['name' => 'Shop admin', 'email' => 'admin@example.test', 'password' => 'Private!Pass123', 'password_confirmation' => 'Private!Pass123'])->assertSessionHasNoErrors()->assertRedirect(route('install.index'));
    }

    public function test_fresh_shop_is_redirected_to_wizard_and_installation_requires_local_key(): void
    {
        $this->get('/')->assertRedirect('/install');
        $this->get(route('install.index'))->assertOk()->assertSee('gi_gadget')->assertSee('Installation key');
        $this->post(route('install.database'), ['driver' => 'sqlite', 'database' => 'attack'])->assertForbidden();
        $this->post(route('install.unlock'), ['installation_key' => 'wrong'])->assertSessionHasErrors('installation_key')->assertSessionMissing('_old_input.installation_key');
        $this->assertFalse(is_file($this->workspace.'/database/attack.sqlite'));
    }

    public function test_full_sqlite_install_creates_only_chosen_shop_and_admin_then_locks_wizard(): void
    {
        Storage::fake('public');
        $this->steps();
        $this->get(route('install.index'))->assertOk()->assertSee('Rental shop A')->assertSee('admin@example.test')->assertDontSee('Private!Pass123');
        $this->post(route('install.finish'))->assertSessionHasNoErrors()->assertRedirect(route('login'));
        $db = DB::connection('gi_setup');
        $this->assertSame(1, $db->table('users')->count());
        $this->assertSame(0, $db->table('products')->count());
        $admin = $db->table('users')->first();
        $this->assertSame('admin@example.test', $admin->email);
        $this->assertTrue(Hash::check('Private!Pass123', $admin->password));
        $this->assertSame(1, $db->table('business_units')->count());
        $this->assertSame('Main showroom', $db->table('business_units')->value('name'));
        $this->assertSame('owner', $db->table('roles')->join('model_has_roles', 'roles.id', '=', 'model_has_roles.role_id')->where('model_id', $admin->id)->value('name'));
        $settings = $db->table('settings')->pluck('value', 'key');
        $this->assertSame('Rental shop A', json_decode($settings['company.name'], true));
        $this->assertSame('USD', json_decode($settings['currency.code'], true));
        Storage::disk('public')->assertExists(json_decode($settings['company.logo_path'], true));
        $env = Dotenv::parse(file_get_contents(config('installation.env_path')));
        $this->assertSame('sqlite', $env['DB_CONNECTION']);
        $this->assertSame($this->workspace.'/database/shop_test.sqlite', $env['DB_DATABASE']);
        $this->assertSame('false', $env['APP_DEBUG']);
        $this->assertTrue(is_file(app(InstallationState::class)->path('installed.lock')));
        $this->assertNull(app(InstallationState::class)->token());
        $this->get(route('install.index'))->assertRedirect('/login');
        $this->post(route('install.finish'))->assertRedirect('/login');
        $this->assertSame(1, $db->table('users')->count());
    }

    public function test_existing_shop_cannot_be_reinstalled_and_prepare_preserves_env_and_password(): void
    {
        $owner = User::create(['name' => 'Existing shop', 'email' => 'old@example.test', 'password' => 'Original!Pass123', 'is_active' => true]);
        $before = file_get_contents(config('installation.env_path'));
        $hash = $owner->password;
        $this->get(route('install.index'))->assertRedirect('/login');
        $this->artisan('gi:prepare')->assertSuccessful();
        $this->assertSame($before, file_get_contents(config('installation.env_path')));
        $this->assertSame($hash, $owner->refresh()->password);
        $this->assertSame(1, User::count());
    }

    public function test_nonempty_database_is_rejected_and_database_password_is_never_flashed(): void
    {
        $this->unlock();
        config(['database.connections.fixture' => array_replace(config('database.connections.sqlite'), ['database' => $this->workspace.'/database/notempty.sqlite', 'url' => null])]);
        touch($this->workspace.'/database/notempty.sqlite');
        DB::connection('fixture')->statement('create table other_shop (id integer)');
        $this->post(route('install.database'), ['driver' => 'sqlite', 'database' => 'notempty', 'db_password' => 'NeverFlash!'])->assertSessionHasErrors('database')->assertSessionMissing('_old_input.db_password');
        $this->assertTrue(DB::connection('fixture')->getSchemaBuilder()->hasTable('other_shop'));
        DB::purge('fixture');
    }

    public function test_environment_writer_round_trips_password_characters_without_expansion_or_new_lines(): void
    {
        $value = 'p@ss"\\$HOME${APP_NAME}# spaces and apostrophe\'';
        app(EnvironmentWriter::class)->write(['DB_PASSWORD' => $value]);
        $parsed = Dotenv::parse(file_get_contents(config('installation.env_path')));
        $this->assertSame($value, $parsed['DB_PASSWORD']);
        $this->expectException(\RuntimeException::class);
        app(EnvironmentWriter::class)->write(['DB_PASSWORD' => "bad\nAPP_DEBUG=true"]);
    }

    public function test_mysql_configuration_keeps_database_credentials_and_disables_url_socket_overrides(): void
    {
        config(['database.connections.mysql.url' => 'mysql://old:old@old/old', 'database.connections.mysql.unix_socket' => '/old/socket']);
        $connection = app(ShopInstaller::class)->connection(['driver' => 'mysql', 'host' => 'db.internal', 'port' => 3307, 'database' => 'rental_shop', 'username' => 'shop_owner', 'password' => 'p@ss$"word']);
        $this->assertSame('db.internal', $connection['host']);
        $this->assertSame(3307, $connection['port']);
        $this->assertSame('rental_shop', $connection['database']);
        $this->assertSame('shop_owner', $connection['username']);
        $this->assertSame('p@ss$"word', $connection['password']);
        $this->assertNull($connection['url']);
        $this->assertSame('', $connection['unix_socket']);
    }

    public function test_prepare_creates_missing_env_and_never_rotates_a_nonempty_key(): void
    {
        unlink(config('installation.env_path'));
        $this->artisan('gi:prepare')->assertSuccessful();
        $first = Dotenv::parse(file_get_contents(config('installation.env_path')));
        $this->assertSame('gi_gadget', $first['APP_NAME']);
        $this->assertStringStartsWith('base64:', $first['APP_KEY']);
        $this->artisan('gi:prepare')->assertSuccessful();
        $second = Dotenv::parse(file_get_contents(config('installation.env_path')));
        $this->assertSame($first['APP_KEY'], $second['APP_KEY']);
        app(EnvironmentWriter::class)->write(['APP_KEY' => str_repeat('a', 32)]);
        $this->artisan('gi:prepare')->assertSuccessful();
        $this->assertSame(str_repeat('a', 32), Dotenv::parse(file_get_contents(config('installation.env_path')))['APP_KEY']);
    }

    public function test_accessory_migration_resumes_after_mysql_left_the_balance_table_without_indexes(): void
    {
        touch($this->workspace.'/database/partial.sqlite');
        config(['database.connections.gi_probe' => array_replace(config('database.connections.sqlite'), ['database' => $this->workspace.'/database/partial.sqlite', 'url' => null])]);
        $original = DB::getDefaultConnection();
        DB::setDefaultConnection('gi_probe');
        try {
            $schema = DB::getSchemaBuilder();
            $schema->create('accessory_stock_balances', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('business_unit_id');
                $table->unsignedBigInteger('product_variant_id');
                $table->integer('qty_on_hand');
            });
            DB::table('accessory_stock_balances')->insert(['business_unit_id' => 1, 'product_variant_id' => 2, 'qty_on_hand' => 7]);
            $migration = require database_path('migrations/2026_01_02_000050_create_accessory_stock_tables.php');
            $migration->up();
            $this->assertTrue($schema->hasIndex('accessory_stock_balances', ['business_unit_id', 'product_variant_id'], 'unique'));
            $this->assertTrue($schema->hasIndex('accessory_stock_balances', ['product_variant_id', 'business_unit_id']));
            $this->assertTrue($schema->hasTable('accessory_stock_movements'));
            $this->assertSame(7, DB::table('accessory_stock_balances')->value('qty_on_hand'));
        } finally {
            DB::setDefaultConnection($original);
        }
    }

    public function test_failed_env_write_can_resume_without_creating_another_owner(): void
    {
        Storage::fake('public');
        $this->steps();
        $this->mock(EnvironmentWriter::class)->shouldReceive('write')->once()->andThrow(new \RuntimeException('disk full'));
        $this->post(route('install.finish'))->assertSessionHasErrors('installation', null, 'default')->assertSessionHas('errors', fn ($errors) => str_contains($errors->first('installation'), 'saving .env'));
        $this->assertFalse(is_file(app(InstallationState::class)->path('installed.lock')));
        $this->assertSame(1, DB::connection('gi_setup')->table('users')->count());
        $original = DB::getDefaultConnection();
        DB::setDefaultConnection('gi_setup');
        $this->assertFalse(app(InstallationState::class)->installed());
        DB::setDefaultConnection($original);
        $this->app->forgetInstance(EnvironmentWriter::class);
        $this->post(route('install.finish'))->assertSessionHasNoErrors()->assertRedirect(route('login'));
        $this->assertSame(1, DB::connection('gi_setup')->table('users')->count());
    }
}
