<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The chat bot's buttons. A tree per context (null = default menu, "school-12" = that school…).
        Schema::create('chat_bot_nodes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_id')->nullable()->constrained('chat_bot_nodes')->cascadeOnDelete();
            $table->string('context', 60)->nullable()->index();
            $table->string('label', 80);                    // the button text
            $table->string('type', 20);                     // answer | menu | faq_group | faq_search | link | form | handoff | webhook | action
            $table->text('content')->nullable();            // answer / intro text shown when tapped
            $table->json('config')->nullable();             // url, faq group, form fields, webhook, action key…
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // What the bot could not answer, what helped, who asked for a person: to improve the FAQs.
        Schema::create('chat_bot_events', function (Blueprint $table) {
            $table->id();
            $table->string('type', 20);                     // unanswered | helpful | not_helpful | handoff
            $table->string('query', 500)->nullable();
            $table->foreignId('faq_id')->nullable()->constrained('faqs')->nullOnDelete();
            $table->foreignId('node_id')->nullable()->constrained('chat_bot_nodes')->nullOnDelete();
            $table->foreignId('ticket_id')->nullable()->constrained('tickets')->nullOnDelete();
            $table->string('context', 60)->nullable();
            $table->timestamp('created_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_bot_events');
        Schema::dropIfExists('chat_bot_nodes');
    }
};
