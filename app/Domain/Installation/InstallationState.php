<?php

namespace App\Domain\Installation;

use Illuminate\Support\Facades\DB;
use Throwable;

class InstallationState
{
    public function path(string $file): string
    {
        return rtrim(config('installation.state_path'), '/').'/'.$file;
    }

    public function installed(): bool
    {
        if (is_file($this->path('installed.lock'))) {
            return true;
        }
        try {
            if (! DB::getSchemaBuilder()->hasTable('users') || ! DB::table('users')->exists()) {
                return false;
            }
            // Resume our own first installation if DB creation completed but .env publication failed.
            if ($this->token() && DB::getSchemaBuilder()->hasTable('settings')) {
                $instance = DB::table('settings')->where('key', 'installation.instance')->value('value');
                if (json_decode((string) $instance, true) === $this->fingerprint()) {
                    return false;
                }
            }

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    public function token(): ?string
    {
        return is_readable($this->path('setup.key')) ? trim(file_get_contents($this->path('setup.key'))) : null;
    }

    public function prepare(): ?string
    {
        if (! is_dir(config('installation.state_path'))) {
            mkdir(config('installation.state_path'), 0700, true);
        }
        if ($this->installed()) {
            $this->complete();

            return null;
        }
        if (! $this->token()) {
            file_put_contents($this->path('setup.key'), bin2hex(random_bytes(24)), LOCK_EX);
            chmod($this->path('setup.key'), 0600);
        }

        return $this->token();
    }

    public function complete(): void
    {
        if (! is_dir(config('installation.state_path'))) {
            mkdir(config('installation.state_path'), 0700, true);
        }
        if (file_put_contents($this->path('installed.lock'), json_encode(['product' => 'gi_gadget', 'installed_at' => gmdate('c')]), LOCK_EX) === false) {
            throw new \RuntimeException('Could not lock the installer.');
        }
        chmod($this->path('installed.lock'), 0600);
        if (is_file($this->path('setup.key'))) {
            unlink($this->path('setup.key'));
        }
    }

    public function fingerprint(): string
    {
        return hash('sha256', (string) $this->token());
    }

    public function requirements(): array
    {
        $items = ['PHP 8.2+' => version_compare(PHP_VERSION, '8.2', '>='), 'PDO SQLite or MySQL' => extension_loaded('pdo_sqlite') || extension_loaded('pdo_mysql'), '.env writable' => is_file(config('installation.env_path')) ? is_writable(config('installation.env_path')) : is_writable(dirname(config('installation.env_path'))), '.env folder writable' => is_writable(dirname(config('installation.env_path'))), 'Storage writable' => is_writable(storage_path()), 'Installation folder writable' => is_dir(config('installation.state_path')) && is_writable(config('installation.state_path')), 'Bootstrap cache writable' => is_writable(base_path('bootstrap/cache')), 'Frontend assets built' => is_file(public_path('build/manifest.json'))];
        foreach (['bcmath', 'mbstring', 'openssl', 'fileinfo', 'intl', 'gd', 'zip'] as $extension) {
            $items['PHP '.$extension] = extension_loaded($extension);
        }

        return $items;
    }
}
