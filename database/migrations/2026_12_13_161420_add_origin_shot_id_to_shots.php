<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('shots', static function (Blueprint $table): void {
            $table->foreignId('origin_shot_id')->nullable()->constrained('shots')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('shots', static function (Blueprint $table): void {
            $table->dropConstrainedForeignId('origin_shot_id');
        });
    }
};
