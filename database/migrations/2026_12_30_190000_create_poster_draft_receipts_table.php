<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('poster_draft_receipts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('episode_id')->nullable()->constrained()->cascadeOnDelete();
            $table->uuid('request_id');
            $table->char('input_hash', 64);
            $table->text('receipt');
            $table->longText('script_text')->nullable();
            $table->timestamp('created_at');
            $table->unique(['owner_id', 'request_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('poster_draft_receipts');
    }
};
