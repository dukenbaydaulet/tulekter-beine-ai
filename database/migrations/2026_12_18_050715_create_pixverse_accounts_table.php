<?php

use App\Services\PixverseAccounts;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. Accounts saved in the private file before this table existed are moved into it.
     */
    public function up(): void
    {
        Schema::create('pixverse_accounts', function (Blueprint $table) {
            $table->string('id', 12)->primary();
            $table->string('name');
            $table->text('token');
            $table->string('username')->nullable();
            $table->boolean('is_photo')->default(false);
            $table->boolean('is_video')->default(false);
            $table->timestamps();
        });

        if (! is_file(PixverseAccounts::file())) {
            return;
        }
        $state = PixverseAccounts::readFile();
        foreach ($state['accounts'] as $account) {
            DB::table('pixverse_accounts')->insert([
                'id' => $account['id'],
                'name' => $account['name'],
                'token' => Crypt::encryptString($account['token']),
                'username' => $account['username'] ?? null,
                'is_photo' => $account['id'] === $state['active_photo'],
                'is_video' => $account['id'] === $state['active_video'],
                'created_at' => $account['added_at'] ?? now(),
                'updated_at' => now(),
            ]);
        }
        File::move(PixverseAccounts::file(), PixverseAccounts::file().'.imported');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('pixverse_accounts');
    }
};
