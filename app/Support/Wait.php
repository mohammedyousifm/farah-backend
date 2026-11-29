<?php

namespace App\Support;

/** How long to wait, in words a person reads: "45 ثانية", "دقيقتين", "12 دقيقة" — never "2733 seconds". */
class Wait
{
    public static function human(int $seconds): string
    {
        $seconds = max(1, $seconds);

        if ($seconds <= 60) {
            return trans_choice('api.wait.seconds', $seconds, ['count' => $seconds]);
        }

        $minutes = (int) ceil($seconds / 60);

        return trans_choice('api.wait.minutes', $minutes, ['count' => $minutes]);
    }
}
