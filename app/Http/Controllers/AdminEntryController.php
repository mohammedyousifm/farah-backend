<?php

namespace App\Http\Controllers;

use App\Enums\UserStatus;
use App\Enums\UserType;
use App\Models\Provider;
use App\Models\User;
use App\Support\AdminEntry;
use Filament\Facades\Filament;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** Signs the admin in to a provider's dashboard as its owner, from a one-time link (see AdminEntry). */
class AdminEntryController extends Controller
{
    public function __invoke(Request $request, string $code): RedirectResponse
    {
        $entry = AdminEntry::redeem($code);
        $provider = $entry ? Provider::find($entry['provider']) : null;
        $admin = $entry ? User::where('type', UserType::Admin->value)->where('status', UserStatus::Active->value)->find($entry['admin']) : null;
        $owner = $provider?->owner;

        // Used already, older than a minute, or the accounts changed meanwhile: nothing is opened.
        abort_unless($provider && $admin && $owner && $owner->type !== UserType::Admin && $owner->status === UserStatus::Active, 403);

        Auth::guard('provider')->login($owner);
        $request->session()->regenerate();
        $request->session()->put(AdminEntry::SESSION_KEY, $admin->id);

        return redirect()->to(Filament::getPanel('provider')->getUrl($provider));
    }
}
