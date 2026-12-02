<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Accounts this install has connected (a Gmail inbox, an Outlook inbox, an IMAP mailbox…).
        Schema::create('integrations', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 30);                 // microsoft | google | imap
            $table->string('name');                          // label shown in the admin ("Support inbox")
            $table->string('account')->nullable();           // the connected address
            $table->string('status', 20)->default('connected'); // connected | error | reconnect
            $table->string('connection_ref')->nullable();    // id of the token on the Connect Hub (OAuth providers)
            $table->text('credentials')->nullable();         // encrypted: IMAP/SMTP host, user, password
            $table->json('settings')->nullable();            // sync cursor, ticket options…
            $table->timestamp('last_sync_at')->nullable();
            $table->text('last_error')->nullable();
            $table->unsignedInteger('error_count')->default(0);
            $table->foreignId('connected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['provider', 'status']);
        });

        // --- Connect Hub (only used on the hub, or a standalone install that is its own hub) ---

        // Installs allowed to connect through this hub. "local" = this app itself.
        Schema::create('hub_installs', function (Blueprint $table) {
            $table->id();
            $table->string('install_id', 64)->unique();
            $table->string('name');
            $table->text('secret');                          // encrypted HMAC secret shared with the install
            $table->json('allowed_hosts');                   // where the hub may send the browser back
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
        });

        // OAuth tokens. The provider's client secret and the refresh tokens never leave the hub.
        Schema::create('hub_connections', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('hub_install_id')->constrained('hub_installs')->cascadeOnDelete();
            $table->string('provider', 30);
            $table->string('account')->nullable();
            $table->text('refresh_token');                   // encrypted
            $table->text('access_token')->nullable();        // encrypted
            $table->timestamp('expires_at')->nullable();
            $table->json('scopes')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hub_connections');
        Schema::dropIfExists('hub_installs');
        Schema::dropIfExists('integrations');
    }
};
