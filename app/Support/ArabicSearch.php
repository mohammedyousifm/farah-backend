<?php

namespace App\Support;

/**
 * Search the way people type Arabic: «جده» finds «جدة», «الملقى» finds «الملقا», «احمد» finds «أحمد»,
 * and «بلاي ستيشن» finds «بلايستيشن» (and the other way round).
 *
 * The typed words and the searched columns are folded the same way: one shape per letter
 * (أ إ آ ٱ → ا, ة → ه, ى → ي, ؤ → و, ئ → ي), no tatweel, no spaces. PHP folds the words, SQL folds the columns.
 */
class ArabicSearch
{
    private const FOLD = ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ة' => 'ه', 'ى' => 'ي', 'ؤ' => 'و', 'ئ' => 'ي', 'ـ' => ''];

    /** How many words of a query are used (each one adds conditions to the query). */
    private const MAX_WORDS = 6;

    /**
     * The words of a query, folded, ready for LIKE. Each word comes as the spellings to look for: usually one;
     * a word written with «ى» is also tried with «ا» («الملقى» / «الملقا»).
     *
     * @return array<int, array<int, string>>
     */
    public static function words(string $text): array
    {
        // Short vowels and other marks people sometimes type (or paste) are not part of the word.
        $text = preg_replace('/[\x{064B}-\x{065F}\x{0670}]/u', '', $text) ?? $text;
        $words = array_slice(array_values(array_filter(preg_split('/\s+/u', trim(mb_strtolower($text))) ?: [], fn (string $word) => $word !== '')), 0, self::MAX_WORDS);

        return array_map(fn (string $word) => array_values(array_unique([
            strtr($word, self::FOLD),
            strtr($word, ['ى' => 'ا'] + self::FOLD),
        ])), $words);
    }

    /** SQL expression for a column folded like the words. $column is a column name from the code, never user input. */
    public static function column(string $column): string
    {
        $sql = "REPLACE({$column}, ' ', '')";
        foreach (self::FOLD as $from => $to) {
            $sql = "REPLACE({$sql}, '{$from}', '{$to}')";
        }

        return $sql;
    }
}
