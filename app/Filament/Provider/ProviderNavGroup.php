<?php

namespace App\Filament\Provider;

use Filament\Support\Contracts\HasLabel;

/** Provider panel sidebar groups, in display order: daily work first, what is set up once last. Labels: lang/{ar,en}/provider.php → nav. */
enum ProviderNavGroup implements HasLabel
{
    case Bookings;
    case Venues;
    case Finance;
    case Account;

    public function getLabel(): string
    {
        return __('provider.nav.'.strtolower($this->name));
    }
}
