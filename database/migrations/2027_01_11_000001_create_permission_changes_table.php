<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FE-M09a: Permission change history table.
 *
 * Records every role assignment/removal and permission grant/revoke for
 * auditor and compliance queries. Rows are append-only (no updates or deletes).
 *
 * PostgreSQL-compatible. Down method drops the table cleanly.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('permission_changes', static function (Blueprint $table): void {
            $table->bigIncrements('id');

            // The user whose permissions changed.
            $table->unsignedBigInteger('user_id');
            $table->foreign('user_id')
                ->references('id')
                ->on('users')
                ->onDelete('restrict');

            // The admin or system actor who made the change.
            $table->unsignedBigInteger('changed_by')->nullable();
            $table->foreign('changed_by')
                ->references('id')
                ->on('users')
                ->onDelete('set null');

            // What happened.
            $table->enum('action', ['GRANTED', 'REVOKED', 'ROLE_ASSIGNED', 'ROLE_REMOVED']);

            // Name of the permission or role that changed.
            $table->string('permission_or_role');

            // Optional human-readable reason (e.g. ticket reference).
            $table->text('reason')->nullable();

            $table->timestamp('created_at')->useCurrent();

            // ── Indexes ───────────────────────────────────────────────────────
            $table->index(['user_id', 'created_at'], 'permission_changes_user_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('permission_changes');
    }
};
