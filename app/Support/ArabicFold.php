<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;

/**
 * Arabic-spelling-insensitive LIKE for any text column, folded inside the SQL:
 * «ابراهيم» finds «إبراهيم», «حمزه» finds «حمزة», harakat never count.
 *
 * Players search a stored folded column instead (players.search_name,
 * NameNormalizer::searchText): it is the biggest and most joined table.
 * The smaller lists (equipment, mail, orders, transactions …) fold the column
 * on the fly with nested REPLACE, which MySQL, MariaDB, PostgreSQL and SQLite
 * all have. Letter case and Latin accents are left to the LIKE itself, as before.
 *
 * Use it through the query macros registered in AppServiceProvider:
 *     $q->whereFolded('subject', $text)->orWhereFolded('beneficiary_name', $text)
 */
final class ArabicFold
{
    /** Every form that reads as the same letter, and what it becomes. Mirror of NameNormalizer::ARABIC. */
    private const SWAP = [
        'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا',
        'ة' => 'ه', 'ى' => 'ي', 'ؤ' => 'و', 'ئ' => 'ي',
    ];

    /** Tatweel, then the harakat a keyboard can type (tanween, fatha … sukun, dagger alef). */
    private const DROP = ['ـ', 'ً', 'ٌ', 'ٍ', 'َ', 'ُ', 'ِ', 'ّ', 'ْ', 'ٰ'];

    /** The typed text folded the same way as the column (case and accents kept for the LIKE). */
    public static function term(string $text): string
    {
        return str_replace(self::DROP, '', strtr($text, self::SWAP));
    }

    /** SQL that folds an already-wrapped column. Only the constants above are inlined. */
    public static function sql(string $wrappedColumn): string
    {
        $sql = $wrappedColumn;
        foreach (self::SWAP as $from => $to) {
            $sql = "REPLACE({$sql}, '{$from}', '{$to}')";
        }
        foreach (self::DROP as $mark) {
            $sql = "REPLACE({$sql}, '{$mark}', '')";
        }

        return $sql;
    }

    /** `column LIKE %text%`, both sides folded. Backs the whereFolded / orWhereFolded macros. */
    public static function where(Builder $query, string $column, string $text, string $boolean = 'and'): Builder
    {
        $operator = $query->getConnection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';

        return $query->whereRaw(
            self::sql($query->getGrammar()->wrap($column)).' '.$operator.' ?',
            ['%'.self::term($text).'%'],
            $boolean,
        );
    }
}
