<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->string('chat_token', 64)->nullable()->unique()->after('channel');   // sha256 of the visitor's token
            $table->timestamp('visitor_last_seen_at')->nullable()->after('chat_token');
            $table->string('page')->nullable()->after('visitor_last_seen_at');          // where the chat started
        });
    }

    public function down(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->dropUnique(['chat_token']);
            $table->dropColumn(['chat_token', 'visitor_last_seen_at', 'page']);
        });
    }
};
