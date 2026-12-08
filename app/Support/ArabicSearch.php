<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;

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

        return array_map(function (string $word) {
            $folded = strtr($word, self::FOLD);
            // «البلياردو» is looked for as «بلياردو» too: names are stored with and without the article.
            $bare = mb_strlen($folded) > 4 && str_starts_with($folded, 'ال') ? mb_substr($folded, 2) : $folded;

            return array_values(array_unique([$folded, strtr($word, ['ى' => 'ا'] + self::FOLD), $bare]));
        }, $words);
    }

    /**
     * A word without its «ي» and «و», for borrowed names people spell both ways («بولنج» / «بولينج»,
     * «كارتينج» / «كارتنج»). Null when too little is left to mean anything.
     */
    public static function loose(string $spelling): ?string
    {
        $loose = str_replace(['ي', 'و'], '', $spelling);

        return $loose !== $spelling && mb_strlen($loose) >= 4 ? $loose : null;
    }

    /** SQL expression for a column folded like the words. $column is a column name from the code, never user input. */
    public static function column(string $column, bool $loose = false): string
    {
        $sql = "REPLACE({$column}, ' ', '')";
        foreach (self::FOLD + ($loose ? ['ي' => '', 'و' => ''] : []) as $from => $to) {
            $sql = "REPLACE({$sql}, '{$from}', '{$to}')";
        }

        return $sql;
    }

    /**
     * Adds "the name holds every typed word, in any spelling" to a query (admin lists): «ساره» finds «سارة».
     * $column is a column name from the code, never user input.
     */
    public static function whereName(Builder $query, string $column, string $term): Builder
    {
        foreach (self::words($term) as $spellings) {
            $query->where(fn ($q) => collect($spellings)->each(fn (string $spelling) => $q->orWhereRaw(
                'LOWER('.self::column($column).') LIKE ?', [Like::contains($spelling)],
            )));
        }

        return $query;
    }
}
