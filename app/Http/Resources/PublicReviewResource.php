<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;

/**
 * A review as any visitor reads it on a store's page: the writer's first name only, and none of the ids
 * (account, order) that the writer's own screens and the panels use.
 */
class PublicReviewResource extends ReviewResource
{
    public function toArray(Request $request): array
    {
        $data = parent::toArray($request);
        unset($data['order_id'], $data['status']);
        $first = trim((string) strtok(trim((string) $this->user?->name), ' '));
        $data['user'] = ['name' => $first !== '' ? $first : null];

        return $data;
    }
}
