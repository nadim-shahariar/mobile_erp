<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\BusinessUnit;
use App\Models\StaffProfile;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Legacy manual owner bootstrap. Normal installations use the browser wizard.
 *
 * Requires explicit credentials and preserves existing owner accounts.
 */
class AdminUserSeeder extends Seeder
{
    public function run(): void
    {
        $email = (string) env('ERP_OWNER_EMAIL', '');
        $password = (string) env('ERP_OWNER_PASSWORD', '');
        if (User::whereHas('roles', fn ($query) => $query->where('name', 'owner'))->exists()) {
            $this->command?->info('Existing owner preserved. Account credentials were not changed.');

            return;
        }
        if (! filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 10) {
            throw new \RuntimeException('Use /install to create the first admin, or explicitly configure ERP_OWNER_EMAIL and a password of at least 10 characters for manual seeding.');
        }

        $owner = User::query()->firstOrCreate(
            ['email' => $email],
            [
                'name' => env('ERP_OWNER_NAME', 'Shop Owner'),
                'password' => $password,
                'is_active' => true,
                'email_verified_at' => now(),
            ],
        );

        if ($owner->roles()->doesntExist()) {
            $owner->assignRole('owner');
        }

        $units = BusinessUnit::query()->ordered()->get();

        if ($units->isNotEmpty() && $owner->businessUnits()->doesntExist()) {
            $owner->businessUnits()->attach($units->pluck('id')->all());

            $units->first()->users()->updateExistingPivot($owner->getKey(), ['is_default' => true]);
        }

        StaffProfile::query()->firstOrCreate(
            ['user_id' => $owner->getKey()],
            [
                'code' => 'EMP-0001',
                'designation' => 'Owner',
                'joined_at' => now()->toDateString(),
            ],
        );

    }
}
