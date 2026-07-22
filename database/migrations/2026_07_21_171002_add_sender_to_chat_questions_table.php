<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chat_questions', function (Blueprint $table) {
            $table->string('sender')->default('ai')->after('session_token');
        });
    }

    public function down(): void
    {
        Schema::table('chat_questions', function (Blueprint $table) {
            $table->dropColumn('sender');
        });
    }
};
