<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The last numbers of each server, whoever asked for them. The page for administrators reads only this.
        Schema::create('lag_seen', function (Blueprint $table): void {
            $table->unsignedInteger('server_id')->primary();
            $table->unsignedBigInteger('at')->index();
            $table->string('verdict', 12)->index();
            $table->text('data');
        });
        Schema::create('lag_watches', function (Blueprint $table): void {
            $table->unsignedInteger('server_id')->primary();
            $table->unsignedInteger('user_id')->nullable();
            $table->boolean('closer')->default(true);
            $table->unsignedBigInteger('asked_at')->default(0)->index();
            $table->unsignedBigInteger('looked_at')->default(0);
            $table->integer('ahead')->default(0);
            $table->timestamps();
        });
        Schema::create('lag_points', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedInteger('server_id');
            $table->unsignedBigInteger('at')->index();
            $table->text('data');
            $table->index(['server_id', 'at']);
        });
        Schema::create('lag_moments', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedInteger('server_id');
            $table->unsignedBigInteger('at')->index();
            $table->mediumText('data');
            $table->index(['server_id', 'at']);
        });
        Schema::create('lag_profiles', function (Blueprint $table): void {
            $table->unsignedInteger('server_id')->primary();
            $table->string('status', 12);
            $table->string('note', 40)->nullable();
            $table->unsignedBigInteger('until')->default(0);
            $table->unsignedBigInteger('at')->default(0);
            $table->mediumText('data')->nullable();
        });
        Schema::create('lag_changes', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedInteger('server_id')->index();
            $table->string('by', 191);
            $table->string('kind', 12);
            $table->string('status', 12);
            $table->text('data');
            $table->timestamps();
        });
        Schema::create('lag_measures', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedInteger('server_id')->index();
            $table->string('by', 191);
            $table->string('status', 12)->index();
            $table->unsignedSmallInteger('minutes');
            $table->unsignedBigInteger('at');
            $table->text('data');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['seen', 'watches', 'points', 'moments', 'profiles', 'changes', 'measures'] as $table) {
            Schema::dropIfExists("lag_$table");
        }
    }
};
