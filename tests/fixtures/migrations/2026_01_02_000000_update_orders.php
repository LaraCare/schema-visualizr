<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema as DBStructure;

return new class extends Migration
{
    public function up(): void
    {
        DBStructure::table('orders', function (Blueprint $schema) {
            $schema->timestamp('placed_at')->nullable()->after('total');
        });
        DBStructure::table('users', fn (Blueprint $schema) => $schema->renameColumn('verified_at', 'email_verified_at'));
    }
};
