<?php

use App\Domain\Installation\EnvironmentWriter;
use App\Domain\Installation\InstallationState;
use Dotenv\Dotenv;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('gi:prepare', function (InstallationState $state, EnvironmentWriter $env) {
    $path = config('installation.env_path');
    if (! is_file($path)) {
        $env->write(['APP_NAME' => 'gi_gadget', 'SESSION_DRIVER' => 'file', 'CACHE_STORE' => 'file', 'QUEUE_CONNECTION' => 'sync']);
    }
    $contents = file_get_contents($path);
    if (trim((string) (Dotenv::parse($contents)['APP_KEY'] ?? config('app.key'))) === '') {
        $key = 'base64:'.base64_encode(Encrypter::generateKey(config('app.cipher')));
        $env->write(['APP_KEY' => $key]);
        config(['app.key' => $key]);
    }
    if ($token = $state->prepare()) {
        $this->info('gi_gadget installer ready. Open /install after starting the server.');
        $this->line('Installation key: '.$token);
    } else {
        $this->info('Existing gi_gadget installation detected. Shop data and account credentials were not changed.');
    }
})->purpose('Prepare first-run installation without overwriting an existing shop');
