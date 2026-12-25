<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Optional payment screenshot of a direct UPI payment: a path on the private disk.
     */
    public function up(): void
    {
        Schema::table('cash_requests', function (Blueprint $table) {
            $table->string('screenshot')->nullable()->after('utr');
        });
    }

    public function down(): void
    {
        Schema::table('cash_requests', function (Blueprint $table) {
            $table->dropColumn('screenshot');
        });
    }
};
