<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tickets', function (Blueprint $table) {
            $table->id();
            $table->string('subject');
            $table->string('status', 20)->default('open');       // open | pending | resolved | closed
            $table->string('priority', 20)->default('normal');   // low | normal | high | urgent
            $table->string('channel', 20)->default('email');     // email | manual
            $table->foreignId('integration_id')->nullable()->constrained('integrations')->nullOnDelete();
            $table->string('requester_name')->nullable();
            $table->string('requester_email')->index();
            $table->string('requester_phone', 40)->nullable();
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('is_unread')->default(true);          // new customer message not seen by staff yet
            $table->timestamp('first_response_at')->nullable();
            $table->timestamp('last_customer_reply_at')->nullable();
            $table->timestamp('last_agent_reply_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('last_activity_at')->nullable()->index();
            $table->timestamps();
            $table->index(['status', 'last_activity_at']);
            $table->index(['assigned_to', 'status']);
        });

        Schema::create('ticket_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->constrained()->cascadeOnDelete();
            $table->string('type', 20);                          // customer | reply | note | auto
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('from_name')->nullable();
            $table->string('from_email')->nullable();
            $table->json('to')->nullable();
            $table->json('cc')->nullable();
            $table->string('subject')->nullable();
            $table->longText('body_html')->nullable();           // sanitised
            $table->longText('quoted_html')->nullable();         // earlier conversation quoted in an email (collapsed)
            $table->longText('body_text')->nullable();
            $table->string('message_id', 500)->nullable()->index();  // RFC 822 Message-ID, for threading
            $table->string('in_reply_to', 500)->nullable();
            $table->text('references')->nullable();
            $table->foreignId('integration_id')->nullable()->constrained('integrations')->nullOnDelete();
            $table->string('external_id')->nullable();           // provider's id (Gmail / Graph id, IMAP UID)
            $table->string('external_thread_id')->nullable();
            $table->string('delivery_status', 20)->nullable();   // queued | sent | failed (replies only)
            $table->text('delivery_error')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->unique(['integration_id', 'external_id']);
        });

        Schema::create('ticket_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_message_id')->constrained()->cascadeOnDelete();
            $table->string('path');
            $table->string('name');
            $table->string('mime', 150)->nullable();
            $table->unsignedBigInteger('size')->default(0);
            $table->string('content_id')->nullable();            // inline image referenced as cid: in the HTML
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_attachments');
        Schema::dropIfExists('ticket_messages');
        Schema::dropIfExists('tickets');
    }
};
