<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('publication_requests', function (Blueprint $table): void {
            $table->unsignedSmallInteger('part_number')->default(1);
            $table->unique(['episode_assembly_id', 'channel_id', 'part_number'], 'episode_channel_part_unique');
        });
        Schema::table('publication_requests', fn(Blueprint $table) => $table->dropUnique(['episode_assembly_id', 'channel_id']));
    }

    public function down(): void
    {
        Schema::table('publication_requests', fn(Blueprint $table) => $table->unique(['episode_assembly_id', 'channel_id']));
        Schema::table('publication_requests', function (Blueprint $table): void {
            $table->dropUnique('episode_channel_part_unique');
            $table->dropColumn('part_number');
        });
    }
};
