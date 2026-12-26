<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Every step is guarded: MySQL DDL is not transactional, so a failed run must be safe to re-run.
    public function up()
    {
        if (!Schema::hasTable('le_broadcast_recipient_token_aliases')) {
            // Tokens of merged duplicate rows live on in sent emails (unsubscribe/pixel/webhook): keep them resolvable.
            Schema::create('le_broadcast_recipient_token_aliases', function (Blueprint $t) {
                $t->id();
                $t->string('token')->unique();
                $t->foreignId('recipient_id')->constrained('le_broadcast_recipients')->cascadeOnDelete();
                $t->timestamps();
            });
        }

        // Collapse duplicate (broadcast_id, email) rows before the unique index: keep the sent row
        // (else the oldest), move events and tokens over, delete the rest.
        $groups = DB::table('le_broadcast_recipients')
            ->select('broadcast_id', 'email')
            ->groupBy('broadcast_id', 'email')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($groups as $g) {
            DB::transaction(function () use ($g) {
                $rows = DB::table('le_broadcast_recipients')
                    ->where('broadcast_id', $g->broadcast_id)->where('email', $g->email)
                    ->orderByRaw('CASE WHEN sent_at IS NULL THEN 1 ELSE 0 END')->orderBy('id')
                    ->get(['id', 'token']);
                $keep = $rows->shift()->id;
                $ids = $rows->pluck('id');
                DB::table('le_broadcast_recipient_token_aliases')->insertOrIgnore($rows->map(fn ($r) => [
                    'token' => $r->token, 'recipient_id' => $keep, 'created_at' => now(), 'updated_at' => now(),
                ])->all());
                DB::table('le_email_events')->whereIn('recipient_id', $ids)->update(['recipient_id' => $keep]);
                DB::table('le_broadcast_recipients')->whereIn('id', $ids)->delete();
            });
        }

        Schema::table('le_broadcast_recipients', function (Blueprint $t) {
            // queued -> sending -> sent | failed | skipped (suppressed)
            if (!Schema::hasColumn('le_broadcast_recipients', 'status')) {
                $t->string('status', 20)->default('queued')->after('token');
            }
            if (!Schema::hasColumn('le_broadcast_recipients', 'error')) {
                $t->string('error', 500)->nullable()->after('status');
            }
        });
        Schema::table('le_broadcast_recipients', function (Blueprint $t) {
            if (!Schema::hasIndex('le_broadcast_recipients', ['broadcast_id', 'email'], 'unique')) {
                $t->unique(['broadcast_id', 'email']);
            }
            if (!Schema::hasIndex('le_broadcast_recipients', ['status', 'updated_at'])) {
                $t->index(['status', 'updated_at']);
            }
        });

        DB::table('le_broadcast_recipients')->whereNotNull('sent_at')->where('status', '!=', 'sent')->update(['status' => 'sent']);
    }

    public function down()
    {
        Schema::table('le_broadcast_recipients', function (Blueprint $t) {
            if (Schema::hasIndex('le_broadcast_recipients', ['status', 'updated_at'])) {
                $t->dropIndex(['status', 'updated_at']);
            }
            if (Schema::hasIndex('le_broadcast_recipients', ['broadcast_id', 'email'], 'unique')) {
                $t->dropUnique(['broadcast_id', 'email']);
            }
        });
        Schema::table('le_broadcast_recipients', function (Blueprint $t) {
            $drop = array_values(array_filter(['status', 'error'], fn ($c) => Schema::hasColumn('le_broadcast_recipients', $c)));
            if ($drop) {
                $t->dropColumn($drop);
            }
        });
        Schema::dropIfExists('le_broadcast_recipient_token_aliases');
    }
};
