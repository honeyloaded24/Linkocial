<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->char('api_key_hash', 64)->nullable()->unique()->after('api_key');
        });

        // Preserve existing customer keys while removing their plaintext copies.
        DB::table('users')
            ->whereNotNull('api_key')
            ->where('api_key', '!=', '')
            ->orderBy('id')
            ->chunkById(500, function ($users): void {
                foreach ($users as $user) {
                    DB::table('users')->where('id', $user->id)->update([
                        'api_key_hash' => hash('sha256', (string) $user->api_key),
                        'api_key' => null,
                    ]);
                }
            });
    }

    public function down(): void
    {
        // Do not recreate plaintext credentials from hashes.
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['api_key_hash']);
            $table->dropColumn('api_key_hash');
        });
    }
};
