<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// P4 household asset care: purchase, warranty, documents, photos, maintenance, spending links.
// Additive only. Existing assets stay valid with null purchase and warranty fields.
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('inventory_assets')) {
            Schema::table('inventory_assets', function (Blueprint $table) {
                $this->nullableColumn($table, 'purchased_on', fn () => $table->date('purchased_on')->nullable());
                $this->nullableColumn($table, 'purchase_amount', fn () => $table->integer('purchase_amount')->nullable());
                $this->nullableColumn($table, 'purchase_currency', fn () => $table->string('purchase_currency', 8)->nullable());
                $this->nullableColumn($table, 'seller', fn () => $table->string('seller', 120)->nullable());
                $this->nullableColumn($table, 'invoice_number', fn () => $table->string('invoice_number', 80)->nullable());
                $this->nullableColumn($table, 'purchase_notes', fn () => $table->text('purchase_notes')->nullable());
                $this->nullableColumn($table, 'purchase_reference', fn () => $table->string('purchase_reference', 80)->nullable());
                $this->nullableColumn($table, 'warranty_provider', fn () => $table->string('warranty_provider', 120)->nullable());
                $this->nullableColumn($table, 'warranty_starts_on', fn () => $table->date('warranty_starts_on')->nullable());
                $this->nullableColumn($table, 'warranty_expires_on', fn () => $table->date('warranty_expires_on')->nullable());
                $this->nullableColumn($table, 'warranty_reference', fn () => $table->string('warranty_reference', 80)->nullable());
                $this->nullableColumn($table, 'warranty_notes', fn () => $table->text('warranty_notes')->nullable());
                $this->nullableColumn($table, 'closed_on', fn () => $table->date('closed_on')->nullable());
                $this->nullableColumn($table, 'close_reason', fn () => $table->string('close_reason', 255)->nullable());
                $this->nullableColumn($table, 'close_notes', fn () => $table->text('close_notes')->nullable());
                $this->nullableColumn($table, 'sale_amount', fn () => $table->integer('sale_amount')->nullable());
                $this->nullableColumn($table, 'sale_currency', fn () => $table->string('sale_currency', 8)->nullable());
                $this->nullableColumn($table, 'sale_recipient', fn () => $table->string('sale_recipient', 120)->nullable());
            });
        }

        if (Schema::hasTable('inventory_settings')) {
            Schema::table('inventory_settings', function (Blueprint $table) {
                $this->nullableColumn($table, 'notify_warranty', fn () => $table->boolean('notify_warranty')->default(true));
                $this->nullableColumn($table, 'notify_maintenance', fn () => $table->boolean('notify_maintenance')->default(true));
                $this->nullableColumn($table, 'warranty_remind_days', fn () => $table->string('warranty_remind_days', 32)->default('30,7'));
                $this->nullableColumn($table, 'warranty_remind_expiry_day', fn () => $table->boolean('warranty_remind_expiry_day')->default(false));
                $this->nullableColumn($table, 'maintenance_remind_days', fn () => $table->string('maintenance_remind_days', 32)->default('7,0'));
                $this->nullableColumn($table, 'maintenance_remind_overdue', fn () => $table->boolean('maintenance_remind_overdue')->default(true));
            });
        }

        $this->createIfMissing('inventory_asset_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('asset_id');
            $table->unsignedBigInteger('maintenance_id')->nullable();
            $table->string('public_id', 32);
            $table->string('category', 32);
            $table->string('title', 120);
            $table->string('original_name', 180)->nullable();
            $table->string('storage_name', 80);
            $table->string('mime', 80);
            $table->unsignedInteger('byte_size');
            $table->char('sha256', 64);
            $table->date('document_on')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('uploaded_by')->nullable();
            $table->timestamps();
            $table->unique(['family_id', 'id']);
            $table->unique(['family_id', 'public_id']);
            $table->unique(['family_id', 'storage_name']);
            $table->index(['family_id', 'asset_id']);
        });

        $this->createIfMissing('inventory_asset_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('asset_id');
            $table->string('public_id', 32);
            $table->string('title', 120)->nullable();
            $table->string('original_name', 180)->nullable();
            $table->string('storage_name', 80);
            $table->string('mime', 80);
            $table->unsignedInteger('byte_size');
            $table->unsignedSmallInteger('width')->nullable();
            $table->unsignedSmallInteger('height')->nullable();
            $table->char('sha256', 64);
            $table->unsignedBigInteger('uploaded_by')->nullable();
            $table->timestamps();
            $table->unique(['family_id', 'id']);
            $table->unique(['family_id', 'public_id']);
            $table->unique(['family_id', 'storage_name']);
            $table->index(['family_id', 'asset_id']);
        });

        $this->createIfMissing('inventory_asset_maintenance', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('asset_id');
            $table->unsignedBigInteger('plan_id')->nullable();
            $table->string('public_id', 32);
            $table->date('serviced_on');
            $table->string('type', 24);
            $table->string('title', 120);
            $table->text('description')->nullable();
            $table->string('provider', 120)->nullable();
            $table->integer('cost_amount')->nullable();
            $table->string('cost_currency', 8)->nullable();
            $table->date('next_service_on')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->unique(['family_id', 'id']);
            $table->unique(['family_id', 'public_id']);
            $table->index(['family_id', 'asset_id']);
            $table->index(['family_id', 'next_service_on']);
        });

        $this->createIfMissing('inventory_asset_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('asset_id');
            $table->string('public_id', 32);
            $table->date('due_on');
            $table->string('type', 24);
            $table->string('title', 120);
            $table->text('notes')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->unsignedBigInteger('completed_maintenance_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->unique(['family_id', 'id']);
            $table->unique(['family_id', 'public_id']);
            $table->index(['family_id', 'asset_id']);
            $table->index(['family_id', 'due_on']);
        });

        $this->createIfMissing('inventory_asset_spends', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('asset_id');
            $table->unsignedBigInteger('spend_id');
            $table->integer('allocated_amount')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->unique(['family_id', 'asset_id', 'spend_id']);
            $table->index(['family_id', 'spend_id']);
        });

        $this->createIfMissing('inventory_asset_conversions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('asset_id');
            $table->unsignedBigInteger('spend_id')->nullable();
            $table->string('idempotency_key', 80);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->unique(['family_id', 'asset_id']);
            $table->unique(['family_id', 'idempotency_key']);
        });

        $this->createIfMissing('inventory_asset_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('asset_id');
            $table->string('kind', 32);
            $table->date('event_on')->nullable();
            $table->json('payload')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['family_id', 'asset_id']);
        });

        $this->createIfMissing('inventory_asset_reminders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('asset_id');
            $table->string('kind', 24);
            $table->string('subject_id', 40);
            $table->date('due_on');
            $table->smallInteger('offset_days');
            $table->date('seeded_on');
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();
            $table->unique(['family_id', 'kind', 'subject_id', 'offset_days', 'due_on'], 'inventory_asset_reminders_unique');
            $table->index(['family_id', 'due_on']);
        });

        $this->indexes();
        $this->constraints();
        $this->sqliteChecks();
    }

    public function down(): void
    {
        $this->dropSqliteChecks();
        Schema::dropIfExists('inventory_asset_reminders');
        Schema::dropIfExists('inventory_asset_events');
        Schema::dropIfExists('inventory_asset_conversions');
        Schema::dropIfExists('inventory_asset_spends');
        Schema::dropIfExists('inventory_asset_plans');
        Schema::dropIfExists('inventory_asset_maintenance');
        Schema::dropIfExists('inventory_asset_photos');
        Schema::dropIfExists('inventory_asset_documents');
    }

    private function nullableColumn(Blueprint $table, string $column, callable $add): void
    {
        if (! Schema::hasColumn($table->getTable(), $column)) {
            $add();
        }
    }

    private function createIfMissing(string $table, callable $define): void
    {
        if (! Schema::hasTable($table)) {
            Schema::create($table, $define);
        }
    }

    private function indexes(): void
    {
        if (! Schema::hasTable('inventory_assets')) {
            return;
        }
        Schema::table('inventory_assets', function (Blueprint $table) {
            if (! $this->indexExists('inventory_assets', 'inventory_assets_warranty_expires_index')) {
                $table->index(['family_id', 'warranty_expires_on'], 'inventory_assets_warranty_expires_index');
            }
            if (! $this->indexExists('inventory_assets', 'inventory_assets_seller_index')) {
                $table->index(['family_id', 'seller'], 'inventory_assets_seller_index');
            }
        });
    }

    private function indexExists(string $table, string $name): bool
    {
        $driver = Schema::getConnection()->getDriverName();
        if ($driver === 'sqlite') {
            return collect(DB::select('PRAGMA index_list('.$table.')'))->contains(fn ($row) => ($row->name ?? '') === $name);
        }
        if ($driver === 'pgsql') {
            return (bool) DB::selectOne('select 1 from pg_indexes where tablename = ? and indexname = ?', [$table, $name]);
        }

        return false;
    }

    private function constraints(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'pgsql') {
            return;
        }
        $this->pgCheck('inventory_assets', 'inventory_assets_purchase_amount_check', 'purchase_amount IS NULL OR purchase_amount >= 0');
        $this->pgCheck('inventory_assets', 'inventory_assets_sale_amount_check', 'sale_amount IS NULL OR sale_amount >= 0');
        $this->pgCheck('inventory_assets', 'inventory_assets_purchase_money_check', '(purchase_amount IS NULL AND (purchase_currency IS NULL OR purchase_currency IS NOT NULL)) OR (purchase_amount IS NOT NULL AND purchase_currency IS NOT NULL)');
        $this->pgCheck('inventory_asset_documents', 'inventory_asset_documents_category_check', "category IN ('invoice', 'receipt', 'warranty', 'manual', 'service_report', 'purchase_agreement', 'insurance', 'other')");
        $this->pgCheck('inventory_asset_maintenance', 'inventory_asset_maintenance_type_check', "type IN ('inspection', 'preventive', 'repair', 'replacement', 'cleaning', 'upgrade', 'other')");
        $this->pgCheck('inventory_asset_maintenance', 'inventory_asset_maintenance_cost_check', 'cost_amount IS NULL OR cost_amount >= 0');
        $this->pgCheck('inventory_asset_plans', 'inventory_asset_plans_type_check', "type IN ('inspection', 'preventive', 'repair', 'replacement', 'cleaning', 'upgrade', 'other')");
        $this->pgCheck('inventory_asset_spends', 'inventory_asset_spends_alloc_check', 'allocated_amount IS NULL OR allocated_amount >= 0');
        $this->pgFk('inventory_asset_documents', 'inventory_asset_documents_asset_fk', 'FOREIGN KEY (family_id, asset_id) REFERENCES inventory_assets (family_id, id)');
        $this->pgFk('inventory_asset_photos', 'inventory_asset_photos_asset_fk', 'FOREIGN KEY (family_id, asset_id) REFERENCES inventory_assets (family_id, id)');
        $this->pgFk('inventory_asset_maintenance', 'inventory_asset_maintenance_asset_fk', 'FOREIGN KEY (family_id, asset_id) REFERENCES inventory_assets (family_id, id)');
        $this->pgFk('inventory_asset_plans', 'inventory_asset_plans_asset_fk', 'FOREIGN KEY (family_id, asset_id) REFERENCES inventory_assets (family_id, id)');
        $this->pgFk('inventory_asset_spends', 'inventory_asset_spends_asset_fk', 'FOREIGN KEY (family_id, asset_id) REFERENCES inventory_assets (family_id, id)');
        $this->pgFk('inventory_asset_conversions', 'inventory_asset_conversions_asset_fk', 'FOREIGN KEY (family_id, asset_id) REFERENCES inventory_assets (family_id, id)');
        $this->pgFk('inventory_asset_events', 'inventory_asset_events_asset_fk', 'FOREIGN KEY (family_id, asset_id) REFERENCES inventory_assets (family_id, id)');
        $this->pgFk('inventory_asset_reminders', 'inventory_asset_reminders_asset_fk', 'FOREIGN KEY (family_id, asset_id) REFERENCES inventory_assets (family_id, id)');
    }

    private function pgCheck(string $table, string $name, string $sql): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }
        DB::statement("ALTER TABLE {$table} DROP CONSTRAINT IF EXISTS {$name}");
        DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$name} CHECK ({$sql})");
    }

    private function pgFk(string $table, string $name, string $sql): void
    {
        if (! Schema::hasTable($table) || ! Schema::hasTable('inventory_assets')) {
            return;
        }
        DB::statement("ALTER TABLE {$table} DROP CONSTRAINT IF EXISTS {$name}");
        DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$name} {$sql}");
    }

    private function sqliteChecks(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'sqlite') {
            return;
        }
        DB::unprepared("CREATE TRIGGER IF NOT EXISTS inventory_assets_purchase_ai BEFORE INSERT ON inventory_assets BEGIN
            SELECT RAISE(ABORT, 'purchase amount must be null or >= 0') WHERE NEW.purchase_amount IS NOT NULL AND NEW.purchase_amount < 0;
            SELECT RAISE(ABORT, 'sale amount must be null or >= 0') WHERE NEW.sale_amount IS NOT NULL AND NEW.sale_amount < 0;
        END");
        DB::unprepared("CREATE TRIGGER IF NOT EXISTS inventory_assets_purchase_au BEFORE UPDATE ON inventory_assets BEGIN
            SELECT RAISE(ABORT, 'purchase amount must be null or >= 0') WHERE NEW.purchase_amount IS NOT NULL AND NEW.purchase_amount < 0;
            SELECT RAISE(ABORT, 'sale amount must be null or >= 0') WHERE NEW.sale_amount IS NOT NULL AND NEW.sale_amount < 0;
        END");
        DB::unprepared("CREATE TRIGGER IF NOT EXISTS inventory_asset_maintenance_cost_ai BEFORE INSERT ON inventory_asset_maintenance BEGIN
            SELECT RAISE(ABORT, 'maintenance cost must be null or >= 0') WHERE NEW.cost_amount IS NOT NULL AND NEW.cost_amount < 0;
        END");
        DB::unprepared("CREATE TRIGGER IF NOT EXISTS inventory_asset_maintenance_cost_au BEFORE UPDATE ON inventory_asset_maintenance BEGIN
            SELECT RAISE(ABORT, 'maintenance cost must be null or >= 0') WHERE NEW.cost_amount IS NOT NULL AND NEW.cost_amount < 0;
        END");
    }

    private function dropSqliteChecks(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'sqlite') {
            return;
        }
        foreach ([
            'inventory_assets_purchase_ai',
            'inventory_assets_purchase_au',
            'inventory_asset_maintenance_cost_ai',
            'inventory_asset_maintenance_cost_au',
        ] as $trigger) {
            DB::unprepared('DROP TRIGGER IF EXISTS '.$trigger);
        }
    }
};
