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
        if ($this->mysql()) {
            Schema::table('customer_payment_checkouts', function (Blueprint $table): void {
                $table->string('cleaning_write_phase', 16)->nullable();
                $table->foreignUuid('cleaning_quote_id')->nullable();
                $table->foreign('cleaning_quote_id', 'cl_checkout_quote_fk')->references('id')->on('cleaning_booking_quotes')->restrictOnDelete();
                $table->foreignUuid('cleaning_extension_id')->nullable();
                $table->foreign('cleaning_extension_id', 'cl_checkout_extension_fk')->references('id')->on('cleaning_v3_live_extension_quotes')->restrictOnDelete();
            });
        } else {
            // Native nullable inline references avoid a SQLite table rebuild
            // while the WP-03 commerce triggers still reference this table.
            DB::statement('ALTER TABLE customer_payment_checkouts ADD COLUMN cleaning_write_phase VARCHAR(16)');
            DB::statement('ALTER TABLE customer_payment_checkouts ADD COLUMN cleaning_quote_id CHAR(36) REFERENCES cleaning_booking_quotes(id) ON DELETE RESTRICT');
            DB::statement('ALTER TABLE customer_payment_checkouts ADD COLUMN cleaning_extension_id CHAR(36) REFERENCES cleaning_v3_live_extension_quotes(id) ON DELETE RESTRICT');
        }
        Schema::table('cleaning_equipment_reservations', function (Blueprint $table): void {
            // The historic asset relationship cascades on delete. This
            // additional restrictive reference protects payment-held assets.
            $table->foreignId('payment_protected_asset_id')->nullable();
            $table->foreign('payment_protected_asset_id', 'cl_payment_asset_fk')
                ->references('id')->on('cleaning_special_service_equipment')->restrictOnDelete();
        });
        DB::table('customer_payment_checkouts')->where('section', 'cleaning')->orderBy('id')->chunkById(100, function ($rows): void {
            foreach ($rows as $row) {
                $hold = json_decode((string) $row->reservation_reference, true, flags: JSON_THROW_ON_ERROR);
                DB::table('customer_payment_checkouts')->where('id', $row->id)->update([
                    'cleaning_quote_id' => isset($hold['extensionId']) ? null : $row->quote_id,
                    'cleaning_extension_id' => $hold['extensionId'] ?? null,
                ]);
            }
        });
        DB::table('cleaning_equipment_reservations')->where(function ($q): void {
            $q->whereNotNull('payment_quote_id')->orWhereIn('cleaning_booking_id',
                DB::table('cleaning_bookings')->whereNotNull('payment_checkout_id')->select('id'));
        })->update(['payment_protected_asset_id' => DB::raw('cleaning_special_service_equipment_id')]);

        $bookingGrant = fn (string $row): string => "EXISTS (SELECT 1 FROM customer_payment_checkouts c WHERE c.section = 'cleaning' AND (c.id = {$row}.payment_checkout_id OR c.id = {$row}.payment_change_hold_id) AND c.cleaning_write_phase IN ('finalizing', 'cancelling', 'extending'))";
        $this->trigger('cleaning_bookings', 'insert', "NEW.payment_checkout_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM customer_payment_checkouts c WHERE c.id = NEW.payment_checkout_id AND c.section = 'cleaning' AND c.purpose = 'initial' AND c.cleaning_write_phase = 'finalizing')");
        $bookingFields = $this->changes('cleaning_bookings', ['customer_id', 'contract_version', 'catalog_version_id', 'property_type', 'booking_kind',
            'base_price', 'addons_total', 'travel_fee', 'total_price', 'discount_amount', 'subtotal_before_discount', 'extension_fee_total',
            'cancellation_fee', 'total_hours', 'estimated_hours', 'number_of_workers', 'scheduled_date', 'scheduled_time', 'platform_coupon_id']);
        $this->trigger('cleaning_bookings', 'update', $this->changed('payment_checkout_id').
            " OR (OLD.payment_checkout_id IS NOT NULL AND (({$bookingFields}) OR (NEW.status = 'cancelled' AND OLD.status <> 'cancelled')) AND NOT ".$bookingGrant('OLD').')');
        $this->trigger('cleaning_bookings', 'delete', 'OLD.payment_checkout_id IS NOT NULL');

        $sessionProtected = fn (string $row): string => "EXISTS (SELECT 1 FROM cleaning_bookings b WHERE b.id = {$row}.cleaning_booking_id AND b.payment_checkout_id IS NOT NULL)";
        $sessionGrant = fn (string $row): string => "EXISTS (SELECT 1 FROM cleaning_bookings b JOIN customer_payment_checkouts c ON (c.id = b.payment_checkout_id OR c.id = b.payment_change_hold_id) WHERE b.id = {$row}.cleaning_booking_id AND c.section = 'cleaning' AND c.cleaning_write_phase IN ('finalizing', 'cancelling', 'extending'))";
        $this->trigger('cleaning_booking_sessions', 'insert', $sessionProtected('NEW').' AND NOT '.$sessionGrant('NEW'));
        $this->trigger('cleaning_booking_sessions', 'delete', $sessionProtected('OLD'));
        $sessionFields = $this->changes('cleaning_booking_sessions', ['cleaning_booking_id', 'occurrence_key', 'appointment_key', 'sequence', 'session_type', 'calculation_mode',
            'scheduled_date', 'scheduled_time', 'duration_hours', 'required_workers', 'supervision_mode', 'base_price', 'addons_total',
            'materials_total', 'special_services_total', 'travel_fee', 'total_price', 'extension_fee_total', 'cancellation_fee', 'price_revision', 'pricing_snapshot']);
        $this->trigger('cleaning_booking_sessions', 'update',
            '('.$sessionProtected('OLD').' OR '.$sessionProtected('NEW').') AND (('.$sessionFields.") OR (NEW.status IN ('cancelled', 'skipped', 'superseded') AND OLD.status <> NEW.status)) AND NOT ".$sessionGrant('OLD'));

        $quoteProtected = 'EXISTS (SELECT 1 FROM customer_payment_checkouts c WHERE c.cleaning_quote_id = OLD.id)';
        $quoteGrant = "EXISTS (SELECT 1 FROM customer_payment_checkouts c WHERE c.cleaning_quote_id = OLD.id AND c.cleaning_write_phase IN ('finalizing', 'releasing'))";
        $quoteFields = $this->changes('cleaning_booking_quotes', ['id', 'customer_id', 'contract_version', 'catalog_version_id',
            'idempotency_key', 'request_hash', 'signature', 'snapshot', 'expires_at']);
        $quoteLinks = $this->changes('cleaning_booking_quotes', ['cleaning_booking_id', 'payment_hold_checkout_id', 'payment_coupon_id', 'v3_confirmed_draft']);
        $this->trigger('cleaning_booking_quotes', 'update', "{$quoteProtected} AND (({$quoteFields}) OR (({$quoteLinks}) AND NOT {$quoteGrant}))");
        $this->trigger('cleaning_booking_quotes', 'delete', $quoteProtected);

        $extensionProtected = 'EXISTS (SELECT 1 FROM customer_payment_checkouts c WHERE c.cleaning_extension_id = OLD.id)';
        $extensionGrant = "EXISTS (SELECT 1 FROM customer_payment_checkouts c WHERE c.cleaning_extension_id = OLD.id AND c.cleaning_write_phase IN ('extending', 'releasing'))";
        $extensionFields = $this->changes('cleaning_v3_live_extension_quotes', ['id', 'cleaning_booking_session_id', 'original_quote_id', 'customer_id', 'command_key',
            'previous_revision', 'next_revision', 'clock_revision', 'payload', 'signature', 'expires_at', 'customer_confirmed_at', 'customer_confirmation_mac',
            'decided_by', 'decided_at', 'decision_mac', 'payment_checkout_id']);
        $extensionChanges = $this->changes('cleaning_v3_live_extension_quotes', ['status', 'applied_revision', 'applied_at', 'applied_allocation_id', 'applied_mac']);
        $this->trigger('cleaning_v3_live_extension_quotes', 'update', "{$extensionProtected} AND (({$extensionFields}) OR (({$extensionChanges}) AND NOT {$extensionGrant}))");
        $this->trigger('cleaning_v3_live_extension_quotes', 'delete', $extensionProtected);

        $equipmentGrant = "EXISTS (SELECT 1 FROM customer_payment_checkouts c WHERE c.cleaning_quote_id = OLD.payment_quote_id AND c.cleaning_write_phase IN ('finalizing', 'releasing'))";
        $equipmentFields = $this->changes('cleaning_equipment_reservations', ['cleaning_special_service_equipment_id', 'payment_protected_asset_id',
            'payment_quote_id', 'cleaning_booking_id', 'cleaning_booking_session_id']);
        $this->trigger('cleaning_equipment_reservations', 'update',
            "(OLD.payment_quote_id IS NOT NULL AND NOT {$equipmentGrant}) OR (OLD.payment_protected_asset_id IS NOT NULL AND OLD.payment_quote_id IS NULL AND ({$equipmentFields}))");
        $this->trigger('cleaning_equipment_reservations', 'delete',
            "(OLD.payment_quote_id IS NOT NULL AND NOT {$equipmentGrant}) OR (OLD.payment_protected_asset_id IS NOT NULL AND OLD.payment_quote_id IS NULL)");
        foreach (['cleaning_v3_cash_movements' => 'cleaning_booking_session_id', 'cleaning_v3_supervisor_cash_accounts' => 'visit_id'] as $table => $visit) {
            $this->trigger($table, 'insert', "EXISTS (SELECT 1 FROM cleaning_booking_sessions s JOIN cleaning_bookings b ON b.id = s.cleaning_booking_id WHERE s.id = NEW.{$visit} AND b.payment_checkout_id IS NOT NULL)");
        }
    }

    public function down(): void
    {
        if (DB::table('customer_payment_checkouts')->where('section', 'cleaning')->exists()) {
            throw new RuntimeException('Cannot remove cleaning payment history protection.');
        }
        foreach (['cleaning_bookings', 'cleaning_booking_sessions', 'cleaning_booking_quotes', 'cleaning_v3_live_extension_quotes',
            'cleaning_equipment_reservations', 'cleaning_v3_cash_movements', 'cleaning_v3_supervisor_cash_accounts'] as $table) {
            foreach (['insert', 'update', 'delete'] as $event) {
                DB::unprepared("DROP TRIGGER IF EXISTS clpay_{$table}_{$event}");
            }
        }
        Schema::table('cleaning_equipment_reservations', function (Blueprint $table): void {
            $table->dropForeign($this->mysql() ? 'cl_payment_asset_fk' : ['payment_protected_asset_id']);
            $table->dropColumn('payment_protected_asset_id');
        });
        if ($this->mysql()) {
            Schema::table('customer_payment_checkouts', function (Blueprint $table): void {
                $table->dropForeign('cl_checkout_quote_fk');
                $table->dropForeign('cl_checkout_extension_fk');
                $table->dropColumn(['cleaning_quote_id', 'cleaning_extension_id', 'cleaning_write_phase']);
            });
        } else {
            foreach (['cleaning_quote_id', 'cleaning_extension_id', 'cleaning_write_phase'] as $column) {
                DB::statement("ALTER TABLE customer_payment_checkouts DROP COLUMN {$column}");
            }
        }
    }

    private function changes(string $table, array $fields): string
    {
        return implode(' OR ', array_map($this->changed(...), array_intersect($fields, Schema::getColumnListing($table))));
    }

    private function changed(string $column): string
    {
        return $this->mysql() ? "NOT (OLD.{$column} <=> NEW.{$column})" : "OLD.{$column} IS NOT NEW.{$column}";
    }

    private function trigger(string $table, string $event, string $condition): void
    {
        $name = "clpay_{$table}_{$event}";
        if ($this->mysql()) {
            DB::unprepared("CREATE TRIGGER {$name} BEFORE {$event} ON {$table} FOR EACH ROW BEGIN IF {$condition} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'PAYMENT_CLEANING_RESOURCE_IMMUTABLE'; END IF; END");
        } else {
            DB::unprepared("CREATE TRIGGER {$name} BEFORE {$event} ON {$table} WHEN {$condition} BEGIN SELECT RAISE(ABORT, 'PAYMENT_CLEANING_RESOURCE_IMMUTABLE'); END");
        }
    }

    private function mysql(): bool
    {
        return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
    }
};
