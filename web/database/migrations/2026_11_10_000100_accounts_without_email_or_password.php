<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Release 3, part A: an account may have no e-mail and no password. Someone who signs in with a phone number, or
        // with Google or Microsoft, never gives either. NULL means "none": the model stores a blank e-mail as NULL, never
        // as '', and the unique index on email lets any number of NULLs sit side by side (SQLite and PostgreSQL both do).
        Schema::table('users', function (Blueprint $table) {
            $table->string('email')->nullable()->change();
            $table->string('password')->nullable()->change();
        });

        // The phone that a text-message code has proved (users.phone stays the free text a person typed on their profile).
        // phone_e164 is the canonical +<country><number> form, 16 characters at most; it is set together with
        // phone_verified_at by trusted code only, and one number belongs to one person.
        Schema::table('users', function (Blueprint $table) {
            $table->string('phone_e164', 16)->nullable()->unique();
            $table->timestamp('phone_verified_at')->nullable();
        });

        // A way in through another service ("Sign in with Google / Microsoft"). It belongs to the person, not to a
        // workspace, so there is no tenant_id, exactly like sign_in_events. tenant_ref is the provider's own organisation
        // id where it has one. email is what the provider said, kept for display; it is never used to find an account.
        // One person has at most one identity per provider, and one provider account belongs to one person. Deleting the
        // person deletes their identities.
        Schema::create('user_identities', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 16); // google | microsoft
            $table->string('subject', 191); // the provider's stable id for the person
            $table->string('tenant_ref', 64)->nullable();
            $table->string('email', 255)->nullable();
            $table->boolean('email_verified')->default(false);
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('last_used_at')->nullable();

            $table->unique(['provider', 'subject']);
            $table->unique(['user_id', 'provider']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_identities');

        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['phone_e164']);
            $table->dropColumn(['phone_e164', 'phone_verified_at']);
        });

        // email and password are left nullable on purpose: putting NOT NULL back would fail as soon as one account without
        // them exists, and that is exactly the data this release lets people create.
    }
};
