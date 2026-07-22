<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->text('suggested_reply')->nullable();
            $table->string('suggested_reply_status')->nullable();
            $table->unsignedBigInteger('suggested_reply_source_message_id')->nullable();
            $table->json('suggested_reply_product_list')->nullable();
            $table->timestamp('suggested_reply_generated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropColumn([
                'suggested_reply',
                'suggested_reply_status',
                'suggested_reply_source_message_id',
                'suggested_reply_product_list',
                'suggested_reply_generated_at',
            ]);
        });
    }
};
