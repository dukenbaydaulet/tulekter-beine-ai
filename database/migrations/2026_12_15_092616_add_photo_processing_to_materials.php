<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('materials', function (Blueprint $table) {
            $table->string('photo_state')->default('original');
            $table->string('enhanced_file')->nullable();
            $table->string('enhanced_second')->nullable();
            $table->text('review_note')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('materials', fn (Blueprint $table) => $table->dropColumn(['photo_state', 'enhanced_file', 'enhanced_second', 'review_note']));
    }
};
