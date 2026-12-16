<?php

use App\Models\Transaction;
use App\Services\Activity\ActivityAction;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Transactions are cancelled, never deleted (spec 2026-12-16): who, when and
 * why are kept on the row. Rows cancelled before this get who/when from the
 * activity log, else from their replacement, else their own clock.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancel_reason', 500)->nullable();
        });

        $this->backfill();
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cancelled_by');
            $table->dropColumn(['cancelled_at', 'cancel_reason']);
        });
    }

    private function backfill(): void
    {
        $morph = (new Transaction)->getMorphClass();

        DB::table('transactions')->where('archived', true)->whereNull('cancelled_at')
            ->select(['id', 'updated_at'])
            ->chunkById(500, function ($rows) use ($morph) {
                foreach ($rows as $row) {
                    $log = DB::table('activity_logs')
                        ->where('subject_type', $morph)
                        ->where('subject_id', $row->id)
                        ->where('action', ActivityAction::TRANSACTION_CANCELLED)
                        ->orderByDesc('id')
                        ->first(['user_id', 'occurred_at']);
                    $replacement = $log ? null : DB::table('transactions')
                        ->where('replaces_transaction_id', $row->id)
                        ->orderBy('id')
                        ->first(['recorded_by_user_id', 'created_at']);

                    $userId = $log->user_id ?? $replacement->recorded_by_user_id ?? null;
                    if ($userId && ! DB::table('users')->where('id', $userId)->exists()) {
                        $userId = null;
                    }

                    DB::table('transactions')->where('id', $row->id)->update([
                        'cancelled_at' => $log->occurred_at ?? $replacement->created_at ?? $row->updated_at,
                        'cancelled_by' => $userId,
                        'cancel_reason' => '—',
                    ]);
                }
            });
    }
};
