<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The design studio as a conversation: each member's own chats with the
 * design assistant. A chat holds its messages and the design brief the
 * assistant keeps; pictures sent in a message stay with that message; a
 * look made in a chat points back to it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('studio_conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('title', 120)->nullable();
            // Once the member renames a chat, the assistant stops retitling it.
            $table->boolean('title_locked')->default(false);
            $table->json('brief')->nullable();
            // Set while the assistant is answering: one turn at a time per chat.
            $table->timestamp('turn_started_at')->nullable();
            $table->timestamp('last_message_at')->nullable();
            $table->timestamp('pinned_at')->nullable();
            $table->timestamps();

            $table->index(['store_id', 'user_id', 'last_message_at']);
        });

        Schema::create('studio_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('studio_conversation_id')->constrained()->cascadeOnDelete();
            $table->string('role', 12);
            // text: words (and the assistant's bubbles); generation: a look being made.
            $table->string('kind', 12)->default('text');
            $table->text('body')->nullable();
            $table->json('payload')->nullable();
            // The browser's id for a message, so a resent message is not stored twice.
            $table->string('client_id', 40)->nullable();
            // The result the member's message is about ("edit version 2").
            $table->unsignedBigInteger('design_id')->nullable();
            $table->foreignId('design_request_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 12)->default('done');
            $table->string('error')->nullable();
            $table->timestamps();

            $table->unique(['studio_conversation_id', 'client_id']);
        });

        Schema::table('design_requests', function (Blueprint $table) {
            $table->foreignId('studio_conversation_id')->nullable()->after('parent_design_id')->constrained()->nullOnDelete();
        });

        Schema::table('design_request_images', function (Blueprint $table) {
            // A picture sent in a chat message: kept with it, never pruned as "staged".
            $table->foreignId('studio_message_id')->nullable()->after('design_request_id')->constrained()->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('design_request_images', function (Blueprint $table) {
            $table->dropConstrainedForeignId('studio_message_id');
        });
        Schema::table('design_requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('studio_conversation_id');
        });
        Schema::dropIfExists('studio_messages');
        Schema::dropIfExists('studio_conversations');
    }
};
