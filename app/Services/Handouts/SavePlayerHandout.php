<?php

namespace App\Services\Handouts;

use App\Models\PlayerHandout;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Saves one player's row: the ticked pieces and the details. The first tick
 * fills the date (today, unless one is sent) and who handed it; unticking
 * everything clears both. Used by the handout page and the player page.
 */
final class SavePlayerHandout
{
    /** @param  array{piece_ids?: ?array, taken_at?: ?string, size?: ?string, shirt_number?: ?string, note?: ?string}  $data */
    public function __invoke(PlayerHandout $row, array $data, ?User $user): PlayerHandout
    {
        return DB::transaction(function () use ($row, $data, $user) {
            $pieceIds = collect($data['piece_ids'] ?? [])->map(fn ($id) => (int) $id)->unique()->values()->all();
            $hadAny = $row->pieces()->exists();
            $row->pieces()->sync($pieceIds);

            if ($pieceIds === []) {
                $takenAt = null;
                $handedBy = null;
            } else {
                $takenAt = ($data['taken_at'] ?? null)
                    ?: ($hadAny ? $row->taken_at?->toDateString() : null)
                    ?: now()->toDateString();
                $handedBy = $hadAny ? ($row->handed_by ?? $user?->id) : $user?->id;
            }

            $row->fill([
                'taken_at' => $takenAt,
                'handed_by' => $handedBy,
                'size' => self::text($data['size'] ?? null),
                'shirt_number' => self::text($data['shirt_number'] ?? null),
                'note' => self::text($data['note'] ?? null),
            ])->save();

            return $row;
        });
    }

    private static function text(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
