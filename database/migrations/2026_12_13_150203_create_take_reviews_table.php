<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('take_reviews', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('prompt_id')->constrained();
            $table->foreignId('user_id')->nullable()->constrained();
            $table->unsignedInteger('version');
            $table->uuid('request_id');
            $table->char('request_hash', 64);
            $table->unsignedBigInteger('media_id');
            $table->char('media_sha256', 64);
            $table->string('decision', 24);
            $table->unsignedInteger('duration_ms');
            $table->unsignedInteger('usable_ms');
            $table->json('observations');
            $table->timestamps();
            $table->unique(['prompt_id', 'version']);
            $table->unique(['prompt_id', 'request_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('take_reviews');
    }
};
