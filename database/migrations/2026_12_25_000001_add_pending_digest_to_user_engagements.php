<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddPendingDigestToUserEngagements extends Migration
{
    public function up()
    {
        Schema::table('user_engagements', function (Blueprint $table) {
            $table->uuid('pending_digest_token')->nullable();
            $table->dateTime('pending_digest_at')->nullable();
        });
    }

    public function down()
    {
        Schema::table('user_engagements', function (Blueprint $table) {
            $table->dropColumn(['pending_digest_token', 'pending_digest_at']);
        });
    }
}
