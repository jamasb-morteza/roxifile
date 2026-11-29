<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_proxies', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 100)->unique();
            $table->string('type', 10);
            $table->string('host');
            $table->unsignedInteger('port');
            $table->text('username')->nullable();
            $table->text('password')->nullable();
            $table->timestamps();
        });
        foreach (['telegram_worker_settings', 'telegram_connections'] as $name) {
            if (DB::getDriverName() === 'sqlite') {
                // SQLite's Laravel table rebuild loses predicates on existing partial indexes.
                DB::statement("ALTER TABLE {$name} ADD COLUMN telegram_proxy_id INTEGER REFERENCES telegram_proxies(id) ON DELETE RESTRICT");
            } else {
                Schema::table($name, function (Blueprint $table): void {
                    $table->foreignId('telegram_proxy_id')->nullable()->constrained('telegram_proxies')->restrictOnDelete();
                });
            }
            Schema::table($name, function (Blueprint $table): void {
                $table->index('telegram_proxy_id');
            });
        }

        $legacy = DB::table('telegram_worker_settings')->where('id', 1)->first();
        if ($legacy && $legacy->proxy_type && $legacy->proxy_host && $legacy->proxy_port) {
            // Existing encrypted values can be copied without decrypting them.
            $id = DB::table('telegram_proxies')->insertGetId([
                'name' => 'Migrated worker proxy', 'type' => $legacy->proxy_type,
                'host' => $legacy->proxy_host, 'port' => $legacy->proxy_port,
                'username' => $legacy->proxy_username, 'password' => $legacy->proxy_password,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('telegram_worker_settings')->where('id', 1)->update(['telegram_proxy_id' => $id]);
        }
    }

    public function down(): void
    {
        foreach (['telegram_connections', 'telegram_worker_settings'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropIndex(['telegram_proxy_id']);
            });
            if (DB::getDriverName() === 'sqlite') {
                DB::statement("ALTER TABLE {$name} DROP COLUMN telegram_proxy_id");
            } else {
                Schema::table($name, function (Blueprint $table): void {
                    $table->dropConstrainedForeignId('telegram_proxy_id');
                });
            }
        }
        Schema::dropIfExists('telegram_proxies');
    }
};
