<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        // Collapse duplicate (broadcast_id, email) rows before the unique index: keep the sent row
        // (else the oldest), move its events over, delete the rest.
        $groups = DB::table('le_broadcast_recipients')
            ->select('broadcast_id', 'email')
            ->groupBy('broadcast_id', 'email')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($groups as $g) {
            $ids = DB::table('le_broadcast_recipients')
                ->where('broadcast_id', $g->broadcast_id)->where('email', $g->email)
                ->orderByRaw('CASE WHEN sent_at IS NULL THEN 1 ELSE 0 END')->orderBy('id')
                ->pluck('id');
            $keep = $ids->shift();
            DB::table('le_email_events')->whereIn('recipient_id', $ids)->update(['recipient_id' => $keep]);
            DB::table('le_broadcast_recipients')->whereIn('id', $ids)->delete();
        }

        Schema::table('le_broadcast_recipients', function (Blueprint $t) {
            // queued -> sending -> sent | failed | skipped (suppressed)
            $t->string('status', 20)->default('queued')->after('token');
            $t->string('error', 500)->nullable()->after('status');
            $t->unique(['broadcast_id', 'email']);
            $t->index(['status', 'updated_at']);
        });

        DB::table('le_broadcast_recipients')->whereNotNull('sent_at')->update(['status' => 'sent']);
    }

    public function down()
    {
        Schema::table('le_broadcast_recipients', function (Blueprint $t) {
            $t->dropIndex(['status', 'updated_at']);
            $t->dropUnique(['broadcast_id', 'email']);
            $t->dropColumn(['status', 'error']);
        });
    }
};
