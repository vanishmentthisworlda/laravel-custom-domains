<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(config('custom-domains.table', 'custom_domains'), function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->morphs('owner');
            $table->string('hostname', 253)->unique();
            $table->string('apex', 253)->index();
            $table->string('kind', 16);            // apex | subdomain
            $table->string('mode', 16);            // zone | record
            $table->boolean('via_operator')->default(false);
            $table->foreignUlid('parent_id')->nullable()->index();
            $table->string('driver', 32);
            $table->string('status', 32)->index();
            $table->string('status_reason', 64)->nullable();
            $table->string('cloudflare_zone_id', 64)->nullable();
            $table->json('nameservers')->nullable();
            $table->json('record_ids')->nullable();
            $table->json('scanned_records')->nullable();
            $table->json('meta')->nullable();
            $table->boolean('replace_existing')->default(false);
            $table->timestamp('nameservers_acknowledged_at')->nullable();
            $table->timestamp('zone_requested_at')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamp('delegation_lost_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(config('custom-domains.table', 'custom_domains'));
    }
};
