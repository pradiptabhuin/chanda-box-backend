<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Optional picture of the organiser's own UPI QR code: a path on the private disk.
     */
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->string('upi_qr')->nullable()->after('upi_payee_name');
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->dropColumn('upi_qr');
        });
    }
};
