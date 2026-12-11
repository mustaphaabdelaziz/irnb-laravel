<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Club banking info kept the RIB twice: "account_number" (labelled «رقم الحساب (RIB)»)
 * and "rib". Only "rib" is printed (payment-order transfer letter), so the settings
 * form now has one field. Move a lone account_number into rib and drop the key.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('website_configs')->whereNotNull('banking_info')->get(['id', 'banking_info'])
            ->each(function ($row) {
                $banking = json_decode((string) $row->banking_info, true);
                if (! is_array($banking) || ! array_key_exists('account_number', $banking)) {
                    return;
                }
                if (blank($banking['rib'] ?? null) && filled($banking['account_number'])) {
                    $banking['rib'] = $banking['account_number'];
                }
                unset($banking['account_number']);
                DB::table('website_configs')->where('id', $row->id)
                    ->update(['banking_info' => json_encode($banking, JSON_UNESCAPED_UNICODE)]);
            });
    }

    public function down(): void
    {
        // The duplicate is not restored: rib holds the same number.
    }
};
