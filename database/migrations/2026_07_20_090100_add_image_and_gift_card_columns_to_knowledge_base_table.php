<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The connection knowledge_base lives on - it's a separate RAG database,
     * not part of the app's default schema.
     */
    protected $connection = 'pgsql_rag';

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::connection('pgsql_rag')->table('knowledge_base', function (Blueprint $table) {
            $table->string('image_url')->nullable();
            $table->boolean('is_gift_card')->default(false);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::connection('pgsql_rag')->table('knowledge_base', function (Blueprint $table) {
            $table->dropColumn(['image_url', 'is_gift_card']);
        });
    }
};
