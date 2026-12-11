<?php

namespace App\Services\TwoFactor;

use App\Models\User;

/** 8 one-time codes for a lost phone. 40 random bits each, so a sha256 hash is enough. */
final class RecoveryCodeService
{
    /** @return list<string> the plain codes, to show once */
    public function generate(User $user): array
    {
        $codes = [];
        for ($i = 0; $i < 8; $i++) {
            $hex = strtoupper(bin2hex(random_bytes(5)));
            $codes[] = substr($hex, 0, 5).'-'.substr($hex, 5);
        }

        $user->forceFill([
            'two_factor_recovery_codes' => array_map(fn (string $c) => hash('sha256', $c), $codes),
        ])->save();

        return $codes;
    }

    public function consume(User $user, string $code): bool
    {
        $clean = strtoupper((string) preg_replace('/[^0-9a-fA-F]/', '', $code));
        if (strlen($clean) !== 10) {
            return false;
        }
        $needle = hash('sha256', substr($clean, 0, 5).'-'.substr($clean, 5));

        $hashes = $user->two_factor_recovery_codes ?? [];
        foreach ($hashes as $i => $hash) {
            if (hash_equals((string) $hash, $needle)) {
                unset($hashes[$i]);
                $user->forceFill(['two_factor_recovery_codes' => array_values($hashes)])->save();

                return true;
            }
        }

        return false;
    }

    public function remaining(User $user): int
    {
        return count($user->two_factor_recovery_codes ?? []);
    }
}
