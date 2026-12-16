<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;

/** Orders stores whose plan pays for a placement before everything else in a venue list. */
class Promoted
{
    /**
     * Ranks the stores that pay above the others, tier by tier (premium first, then professional). Within a tier
     * the caller's own order decides. With $withinKm (the query then has `distance_km`, see Geo) the tiers count
     * only near the customer: a paying store in another city does not go above the ones around the corner.
     *
     * @param  array<int, array<int, int>>  $tiers  provider ids, best tier first
     */
    public static function tiers(Builder $query, array $tiers, ?float $withinKm = null): Builder
    {
        $near = $withinKm === null ? '' : ' and distance_km <= '.$withinKm;
        $when = '';
        foreach (array_values($tiers) as $rank => $ids) {
            if ($ids !== []) {
                $when .= ' when venues.provider_id in ('.implode(',', array_map('intval', $ids)).")$near then $rank";
            }
        }

        return $when === '' ? $query : $query->orderByRaw("case$when else ".count($tiers).' end');
    }
}
