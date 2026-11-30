<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Register PHP 8.6 on installs seeded before it existed. Disabled by default,
     * like every FPM version above 8.1; an existing row is never touched.
     */
    public function up(): void
    {
        DB::table('php_versions')->insertOrIgnore([
            'slug' => '8.6',
            'fpm_pool_dir' => '/etc/php/8.6/fpm/pool.d',
            'fpm_service_name' => 'php8.6-fpm',
            'is_enabled' => false,
            'sort_order' => 86,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * No-op: domains may already point at the 8.6 row, so it is not deleted.
     */
    public function down(): void {}
};
