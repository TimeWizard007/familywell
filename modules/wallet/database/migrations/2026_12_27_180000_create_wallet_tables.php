<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Family Wallet P1: loyalty, membership, named, family and custom cards. Card numbers and code
// payloads are encrypted on the model. photo_path and barcode_format are reserved for P2 scanning
// and private card photos; P1 stores them unused. Child tables carry family_id so demo wipe and
// family isolation stay uniform.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wallet_cards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id');
            $table->foreignId('owner_user_id');
            $table->foreignId('created_by');
            $table->string('type', 20);
            $table->string('name');
            $table->text('card_number')->nullable();
            $table->text('code_payload')->nullable();
            $table->string('last4', 8)->nullable();
            $table->string('barcode_format', 32)->nullable();
            $table->string('photo_path')->nullable();
            $table->foreignId('cardholder_user_id')->nullable();
            $table->string('cardholder_name')->nullable();
            $table->date('expires_on')->nullable();
            $table->text('notes')->nullable();
            $table->string('color', 20)->default('slate');
            $table->string('visibility', 20)->default('private');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('wallet_card_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id');
            $table->foreignId('wallet_card_id');
            $table->foreignId('user_id');
            $table->timestamps();
            $table->unique(['wallet_card_id', 'user_id']);
        });

        Schema::create('wallet_card_favorites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id');
            $table->foreignId('wallet_card_id');
            $table->foreignId('user_id');
            $table->timestamps();
            $table->unique(['wallet_card_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wallet_card_favorites');
        Schema::dropIfExists('wallet_card_members');
        Schema::dropIfExists('wallet_cards');
    }
};
