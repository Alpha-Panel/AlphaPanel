<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('domain_django_apps', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('domain_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            $table->string('server_type', 8)->default('wsgi');
            $table->string('app_module')->default('config.wsgi:application');
            $table->unsignedSmallInteger('workers')->default(3);
            $table->unsignedSmallInteger('timeout')->default(30);
            $table->string('project_dir')->default('httpdocs');
            $table->string('venv_dir')->default('venv');
            $table->string('static_url')->default('/static/');
            $table->string('static_dir')->nullable();
            $table->string('media_url')->default('/media/');
            $table->string('media_dir')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('domain_django_apps');
    }
};
