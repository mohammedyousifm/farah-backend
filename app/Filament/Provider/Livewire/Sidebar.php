<?php

namespace App\Filament\Provider\Livewire;

use App\Models\Provider;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Livewire\Sidebar as BaseSidebar;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Contracts\View\View;

/**
 * The store menu, also on "My account": that page belongs to the person, so its address names no store and the menu
 * came out empty. The view sets the store while the menu is drawn and takes it away again: Filament ties every later
 * request of a page to the store it was drawn with, so it must not stay set for the page itself.
 */
class Sidebar extends BaseSidebar
{
    #[Unexposed]
    public function render(): View
    {
        return view('filament.provider.sidebar', ['menuStore' => Filament::getTenant() ? null : $this->menuStore()]);
    }

    /** The store the person came from, or their first one. */
    private function menuStore(): ?Provider
    {
        $user = Filament::auth()->user();

        if (! $user instanceof User) {
            return null;
        }

        $stores = $user->activeProviderList();
        $path = explode('/', trim((string) parse_url(url()->previous(), PHP_URL_PATH), '/'));

        return $stores->firstWhere('slug', $path[1] ?? null) ?? $stores->first();
    }
}
