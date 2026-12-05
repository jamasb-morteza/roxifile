<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("CREATE INDEX files_plaintext_duplicate_lookup ON files (user_id, checksum, size) WHERE deleted_at IS NULL AND encryption_header IS NULL AND status = 'uploaded' AND checksum IS NOT NULL");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX files_plaintext_duplicate_lookup');
    }
};
