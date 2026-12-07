<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Additive only: existing rows keep working (python_version=system, package_manager=auto). */
    public function up(): void
    {
        Schema::table('domain_django_apps', function (Blueprint $table): void {
            $table->string('python_version', 10)->default('system')->after('server_type');
            $table->string('package_manager', 10)->default('auto')->after('python_version');
            $table->string('settings_module', 150)->nullable()->after('package_manager');
            $table->text('env')->nullable()->after('settings_module');
            $table->boolean('allow_migrate')->default(true)->after('env');
            $table->unsignedInteger('max_requests')->nullable()->after('allow_migrate');
            $table->string('health_path', 150)->nullable()->after('max_requests');
        });
    }

    public function down(): void
    {
        Schema::table('domain_django_apps', function (Blueprint $table): void {
            $table->dropColumn([
                'python_version', 'package_manager', 'settings_module', 'env',
                'allow_migrate', 'max_requests', 'health_path',
            ]);
        });
    }
};
