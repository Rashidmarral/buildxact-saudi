<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "system is working very slow now... take too much time to load on
 * going any page" — the main layout runs two queries against this table
 * on every single authenticated page load (the notification bell's
 * recent list and unread count). The morphs() index already narrows
 * both down to one user's own rows, but the unread count still has to
 * scan all of them to filter by read_at — fine for a handful of rows,
 * a real cost once a user has accumulated hundreds/thousands over
 * months of use. Extends the existing (notifiable_type, notifiable_id)
 * index with read_at so that filter is covered too.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->index(['notifiable_type', 'notifiable_id', 'read_at'], 'notifications_notifiable_read_at_index');
        });
    }

    public function down(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->dropIndex('notifications_notifiable_read_at_index');
        });
    }
};
