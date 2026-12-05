<?php

namespace App\Filament\Provider;

use Filament\Support\Contracts\HasLabel;

/** Provider panel sidebar groups, in display order. Labels: lang/{ar,en}/provider.php → nav. */
enum ProviderNavGroup implements HasLabel
{
    case Account;
    case Venues;
    case Bookings;
    case Finance;

    public function getLabel(): string
    {
        return __('provider.nav.'.strtolower($this->name));
    }
}
