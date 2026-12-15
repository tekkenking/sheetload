<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('sheetload.connection');
    }

    public function up(): void
    {
        Schema::connection($this->getConnection())->table('sheet_uploads', function (Blueprint $table) {
            $table->unsignedInteger('rows_checked')->default(0);
            $table->unsignedInteger('rows_bad')->default(0);
            $table->string('problems')->nullable();            // the list of bad rows, on the same disk as the file
            $table->timestamp('checked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::connection($this->getConnection())->table('sheet_uploads', function (Blueprint $table) {
            $table->dropColumn(['rows_checked', 'rows_bad', 'problems', 'checked_at']);
        });
    }
};
