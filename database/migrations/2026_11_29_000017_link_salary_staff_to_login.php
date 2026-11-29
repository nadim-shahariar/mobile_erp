<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('staff_members', function (Blueprint $t) {
            $t->foreignId('user_id')->nullable()->constrained('users');
            $t->unique(['business_unit_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::table('staff_members', function (Blueprint $t) {
            $t->dropUnique(['business_unit_id', 'user_id']);
            $t->dropConstrainedForeignId('user_id');
        });
    }
};
