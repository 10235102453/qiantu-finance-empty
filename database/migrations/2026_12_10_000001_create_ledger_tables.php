<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            $schemaPath = database_path('local-schema.sql');
            if (is_file($schemaPath)) {
                DB::unprepared((string) file_get_contents($schemaPath));
                return;
            }
        }

        $isSqlite = DB::getDriverName() === 'sqlite';

        Schema::create('ledgers', function (Blueprint $table): void {
            $table->id();
            $table->string('owneruuid', 64)->unique('uq_ledgers_owneruuid');
            $table->string('name', 64)->default('个人账本');
            $table->char('currency', 3)->default('CNY');
            $table->unsignedBigInteger('version')->default(0);
            $table->string('creatoruuid', 64);
            $table->bigInteger('createtime');
            $table->string('modifieruuid', 64);
            $table->bigInteger('modifytime');
            $table->bigInteger('deletedtime')->nullable();
        });

        Schema::create('accounts', function (Blueprint $table) use ($isSqlite): void {
            $table->id();
            $table->unsignedBigInteger('ledgerid');
            $table->string('name', 40);
            $table->string('accounttype', 32);
            if ($isSqlite) {
                $table->text('initialamount')->default('0.00');
            } else {
                $table->decimal('initialamount', 18, 2)->default(0.00);
            }
            $table->char('currency', 3)->default('CNY');
            $table->string('icon', 64)->default('');
            $table->boolean('enabled')->default(true);
            $table->string('creatoruuid', 64);
            $table->bigInteger('createtime');
            $table->string('modifieruuid', 64);
            $table->bigInteger('modifytime');

            $table->index(['ledgerid', 'id'], 'idx_accounts_ledgerid');
            $table->foreign('ledgerid')->references('id')->on('ledgers')->restrictOnDelete();
        });

        Schema::create('categories', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('ledgerid');
            $table->string('name', 40);
            $table->string('direction', 16);
            $table->string('icon', 64)->default('');
            $table->integer('sortorder')->default(0);
            $table->boolean('enabled')->default(true);
            $table->string('creatoruuid', 64);
            $table->bigInteger('createtime');
            $table->string('modifieruuid', 64);
            $table->bigInteger('modifytime');

            $table->index(['ledgerid', 'sortorder', 'id'], 'idx_categories_ledger_sort');
            $table->foreign('ledgerid')->references('id')->on('ledgers')->restrictOnDelete();
        });

        Schema::create('transactions', function (Blueprint $table) use ($isSqlite): void {
            $table->id();
            $table->unsignedBigInteger('ledgerid');
            $table->unsignedBigInteger('accountid');
            $table->unsignedBigInteger('categoryid');
            $table->string('direction', 16);
            if ($isSqlite) {
                $table->text('amount');
            } else {
                $table->decimal('amount', 18, 2);
            }
            $table->char('currency', 3)->default('CNY');
            $table->bigInteger('occurredtime');
            $table->bigInteger('recordedtime');
            $table->string('note', 200)->default('');
            $table->text('taglist');
            $table->unsignedInteger('version')->default(1);
            $table->string('idempotencykey', 80)->nullable();
            $table->char('requesthash', 64)->nullable();
            $table->string('creatoruuid', 64);
            $table->bigInteger('createtime');
            $table->string('modifieruuid', 64);
            $table->bigInteger('modifytime');
            $table->bigInteger('deletedtime')->nullable();

            $table->index(
                ['ledgerid', 'deletedtime', 'occurredtime', 'createtime', 'id'],
                'idx_transactions_ledger_order'
            );
            $table->unique(['ledgerid', 'idempotencykey'], 'uq_transactions_ledger_idempotency');
            $table->index(['ledgerid', 'accountid'], 'idx_transactions_ledger_account');
            $table->index(['ledgerid', 'categoryid'], 'idx_transactions_ledger_category');

            $table->foreign('ledgerid')->references('id')->on('ledgers')->restrictOnDelete();
            $table->foreign('accountid')->references('id')->on('accounts')->restrictOnDelete();
            $table->foreign('categoryid')->references('id')->on('categories')->restrictOnDelete();
        });

        Schema::create('auditlogs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('ledgerid');
            $table->string('objecttype', 32);
            $table->unsignedBigInteger('objectid');
            $table->string('operation', 32);
            $table->string('requestid', 64)->nullable();
            $table->longText('beforejson')->nullable();
            $table->longText('afterjson')->nullable();
            $table->string('creatoruuid', 64);
            $table->bigInteger('createtime');

            $table->index(['ledgerid', 'createtime', 'id'], 'idx_auditlogs_ledger_time');
            $table->foreign('ledgerid')->references('id')->on('ledgers')->restrictOnDelete();
        });

        Schema::create('changes', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('ledgerid');
            $table->unsignedBigInteger('version');
            $table->string('objecttype', 32);
            $table->unsignedBigInteger('objectid');
            $table->string('operation', 32);
            $table->string('creatoruuid', 64);
            $table->bigInteger('createtime');

            $table->unique(['ledgerid', 'version'], 'uq_changes_ledger_version');
            $table->foreign('ledgerid')->references('id')->on('ledgers')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('changes');
        Schema::dropIfExists('auditlogs');
        Schema::dropIfExists('transactions');
        Schema::dropIfExists('categories');
        Schema::dropIfExists('accounts');
        Schema::dropIfExists('ledgers');
    }
};
