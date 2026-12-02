<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->timestamp('edited_at')->nullable()->after('posted_at');
            $table->foreignId('edited_by')->nullable()->after('edited_at')->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('edit_count')->default(0)->after('edited_by');
        });
    }

    public function down(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->dropConstrainedForeignId('edited_by');
            $table->dropColumn(['edited_at', 'edit_count']);
        });
    }
};
