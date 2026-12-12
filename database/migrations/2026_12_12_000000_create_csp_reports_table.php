<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('csp_reports', function (Blueprint $table) {
            $table->id();
            $table->char('hash', 64)->unique();
            $table->string('directive', 64);
            $table->string('blocked_uri');
            $table->string('document_path');
            $table->string('source_file')->nullable();
            $table->unsignedInteger('line')->nullable();
            $table->string('sample')->nullable();
            $table->unsignedInteger('count')->default(1);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('csp_reports');
    }
};
