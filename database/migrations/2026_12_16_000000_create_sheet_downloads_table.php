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
        Schema::connection($this->getConnection())->create('sheet_downloads', function (Blueprint $table) {
            $table->id();
            $table->string('export');                          // the export class
            $table->string('name');                            // what the person gets: "Payments.xlsx"
            $table->string('disk');
            $table->string('path')->nullable();                // the file, once it is ready and until it is deleted
            $table->json('options')->nullable();               // whatever the application passed along
            $table->string('status', 20)->default('waiting');
            $table->unsignedBigInteger('rows_total')->nullable();
            $table->unsignedBigInteger('rows_read')->default(0);
            $table->unsignedBigInteger('rows_written')->default(0);
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->text('failure')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'id']);
        });
    }

    public function down(): void
    {
        Schema::connection($this->getConnection())->dropIfExists('sheet_downloads');
    }
};
