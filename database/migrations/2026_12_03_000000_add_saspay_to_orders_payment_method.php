<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const METHODS = "ENUM('credit_card','paypal','stripe','cash_on_delivery','bank_transfer','moneyfusion','saspay')";

    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE orders MODIFY COLUMN payment_method '.self::METHODS.' NULL');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE orders MODIFY COLUMN payment_method ENUM('credit_card','paypal','stripe','cash_on_delivery','bank_transfer','moneyfusion') NULL");
        }
    }
};
