<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

abstract class Controller
{
    /** Page size of a customer list: what the app asked for, at least 1 and at most farah.api.max_per_page. */
    protected function perPage(Request $request, int $default = 20): int
    {
        return min(max($request->integer('per_page', $default), 1), (int) config('farah.api.max_per_page', 50));
    }
}
