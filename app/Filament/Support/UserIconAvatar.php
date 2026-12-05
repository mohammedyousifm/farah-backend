<?php

namespace App\Filament\Support;

use Filament\AvatarProviders\Contracts\AvatarProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/**
 * The dashboards' default avatar: a person icon drawn as an inline SVG (not the name's initials). Filament's
 * default asks ui-avatars.com, which costs an outside request on every page and sends the person's name there.
 */
class UserIconAvatar implements AvatarProvider
{
    public function get(Model|Authenticatable $record): string
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64"><rect width="64" height="64" fill="#9b1bb8"/>'
            .'<circle cx="32" cy="25" r="10" fill="#fff"/><path d="M12 56c0-11 9-19 20-19s20 8 20 19v8H12z" fill="#fff"/></svg>';

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }
}
