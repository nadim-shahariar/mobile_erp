<?php

namespace App\Http\Controllers\Installation;

use App\Domain\Installation\InstallationState;
use App\Domain\Installation\ShopInstaller;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;

class InstallController extends Controller
{
    private function guard(Request $request): void
    {
        abort_unless(config('installation.enabled'), 404);
        $state = app(InstallationState::class);
        abort_if($state->installed(), 403);
        abort_unless($state->token() && hash_equals($state->fingerprint(), (string) $request->session()->get('gi_install.authorized', '')), 403);
    }

    public function index(Request $request)
    {
        abort_unless(config('installation.enabled'), 404);
        $state = app(InstallationState::class);
        $authorized = $state->token() && hash_equals($state->fingerprint(), (string) $request->session()->get('gi_install.authorized', ''));
        $step = $authorized ? (int) $request->session()->get('gi_install.step', 2) : 1;

        return response()->view('installation.wizard', ['step' => $step, 'prepared' => (bool) $state->token(), 'requirements' => $state->requirements(), 'shop' => $request->session()->get('gi_install.shop', []), 'admin' => $request->session()->get('gi_install.admin', []), 'logoPath' => $request->session()->get('gi_install.logo'), 'databaseInfo' => $request->session()->get('gi_install.database_summary', [])])->header('Cache-Control', 'no-store, private');
    }

    public function unlock(Request $request)
    {
        abort_unless(config('installation.enabled'), 404);
        $state = app(InstallationState::class);
        abort_if($state->installed(), 403);
        $request->validate(['installation_key' => 'required|string|max:128']);
        if (! $state->token() || ! hash_equals($state->token(), $request->string('installation_key')->toString())) {
            throw ValidationException::withMessages(['installation_key' => 'Use the installation key printed by php artisan gi:prepare.']);
        }
        if (in_array(false, $state->requirements(), true)) {
            throw ValidationException::withMessages(['requirements' => 'Resolve the requirements below before continuing.']);
        }
        $request->session()->regenerate();
        $request->session()->put(['gi_install.authorized' => $state->fingerprint(), 'gi_install.step' => 2]);

        return redirect()->route('install.index');
    }

    public function database(Request $request, ShopInstaller $installer)
    {
        $this->guard($request);
        $data = $request->validate(['driver' => 'required|in:mysql,mariadb,sqlite', 'host' => 'required_unless:driver,sqlite|nullable|string|max:255|not_regex:/[\r\n\x00]/', 'port' => 'required_unless:driver,sqlite|nullable|integer|min:1|max:65535', 'database' => 'required|string|max:64|regex:/^[A-Za-z0-9_-]+$/', 'username' => 'required_unless:driver,sqlite|nullable|string|max:128|not_regex:/[\r\n\x00]/', 'db_password' => 'nullable|string|max:255|not_regex:/[\r\n\x00]/']);
        $data['password'] = $data['db_password'] ?? '';
        unset($data['db_password']);
        $installer->testConnection($data);
        $request->session()->put(['gi_install.database' => Crypt::encryptString(json_encode($data)), 'gi_install.database_summary' => array_diff_key($data, ['password' => true]), 'gi_install.step' => 3]);

        return redirect()->route('install.index');
    }

    public function shop(Request $request)
    {
        $this->guard($request);
        abort_unless($request->session()->has('gi_install.database'), 403);
        $data = $request->validate(['name' => 'required|string|max:180', 'address' => 'nullable|string|max:255', 'phone' => 'nullable|string|max:120', 'email' => 'nullable|email|max:190', 'currency_code' => 'required|regex:/^[A-Za-z]{3}$/', 'currency_symbol' => 'required|string|max:8', 'timezone' => 'required|timezone', 'unit_name' => 'required|string|max:180', 'logo' => 'nullable|image|mimes:png,jpg,jpeg,webp|max:2048']);
        $data['currency_code'] = strtoupper($data['currency_code']);
        if ($request->hasFile('logo')) {
            $path = $request->file('logo')->store('branding/logos', 'public');
            if (! $path) {
                throw ValidationException::withMessages(['logo' => 'Could not save the logo. Check storage permissions.']);
            } $request->session()->put('gi_install.logo', $path);
        }
        unset($data['logo']);
        $request->session()->put(['gi_install.shop' => $data, 'gi_install.step' => 4]);

        return redirect()->route('install.index');
    }

    public function admin(Request $request)
    {
        $this->guard($request);
        abort_unless($request->session()->has('gi_install.shop'), 403);
        $data = $request->validate(['name' => 'required|string|max:120', 'email' => 'required|email|max:190', 'password' => ['required', 'string', 'min:10', 'max:72', 'confirmed', function ($attribute, $value, $fail) {
            if (strlen($value) > 72 || str_contains($value, "\0")) {
                $fail('Use a password of at most 72 bytes without null characters.');
            }
        }]]);
        $data['email'] = mb_strtolower($data['email']);
        $request->session()->put(['gi_install.admin' => array_diff_key($data, ['password' => true]), 'gi_install.admin_secret' => Crypt::encryptString($data['password']), 'gi_install.step' => 5]);

        return redirect()->route('install.index');
    }

    public function back(Request $request, int $step)
    {
        $this->guard($request);
        abort_unless($step >= 2 && $step <= (int) $request->session()->get('gi_install.step', 2), 403);
        $request->session()->put('gi_install.step', $step);

        return redirect()->route('install.index');
    }

    public function finish(Request $request, ShopInstaller $installer)
    {
        $this->guard($request);
        abort_unless((int) $request->session()->get('gi_install.step') === 5, 403);
        $database = json_decode(Crypt::decryptString($request->session()->get('gi_install.database')), true);
        $admin = $request->session()->get('gi_install.admin');
        $admin['password'] = Crypt::decryptString($request->session()->get('gi_install.admin_secret'));
        $installer->install($database, $request->session()->get('gi_install.shop'), $admin, $request->session()->get('gi_install.logo'), $request->root());
        $request->session()->forget('gi_install');
        $request->session()->regenerate();

        return redirect()->route('login')->with('status', 'gi_gadget installation complete. Sign in with your shop admin email and password.');
    }
}
