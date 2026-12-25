<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Separate migration so existing installs get it; existing rows stay NULL (NULLs never collide).
    public function up()
    {
        Schema::table('le_email_events', function (Blueprint $t) {
            $t->string('sg_event_id', 100)->nullable()->after('recipient_id');
            $t->unique('sg_event_id');
        });
    }

    public function down()
    {
        Schema::table('le_email_events', function (Blueprint $t) {
            $t->dropUnique(['sg_event_id']);
            $t->dropColumn('sg_event_id');
        });
    }
};
