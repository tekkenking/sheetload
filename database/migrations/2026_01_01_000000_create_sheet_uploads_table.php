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
        Schema::connection($this->getConnection())->create('sheet_uploads', function (Blueprint $table) {
            $table->id();
            $table->string('import');                          // the import class
            $table->string('name');                            // the file's own name, to show people
            $table->string('disk');
            $table->string('path');
            $table->char('fingerprint', 64)->unique();         // the same content for the same import is taken once
            $table->json('options')->nullable();               // whatever the application passed along
            $table->string('status', 20)->default('waiting');
            $table->unsignedInteger('sheet')->default(0);      // where loading goes on: sheet (from 0) and last row saved
            $table->unsignedInteger('row')->default(0);
            $table->unsignedInteger('rows_read')->default(0);
            $table->unsignedInteger('rows_added')->default(0);
            $table->unsignedInteger('rows_repeated')->default(0);
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedInteger('failed_row')->nullable();
            $table->text('failure')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'id']);
        });
    }

    public function down(): void
    {
        Schema::connection($this->getConnection())->dropIfExists('sheet_uploads');
    }
};
