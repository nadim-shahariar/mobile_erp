<?php

return [
    'enabled' => env('GI_INSTALLER_ENABLED', true),
    'state_path' => storage_path('app/private/gi-installation'),
    'sqlite_path' => database_path(),
    'env_path' => base_path('.env'),
];
