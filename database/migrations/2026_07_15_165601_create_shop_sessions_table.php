<?php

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
        Schema::create('shop_sessions', function (Blueprint $table) {
$table->string('id')->primary();
$table->string('shop');
$table->string('state');
$table->boolean('is_online')->default(false);
$table->string('scope')->nullable();
$table->text('access_token')->nullable();
$table->timestamp('expires')->nullable();
$table->index('shop');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('shop_sessions');
    }
};
