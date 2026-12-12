<?php

namespace App\Filament\Support;

use Filament\AvatarProviders\Contracts\AvatarProvider;
use Illuminate\Database\Eloquent\Model;

/**
 * User-menu avatar drawn inline. Filament's default asks ui-avatars.com for the image, which would
 * send the admin's initial to a third party on every page of the panel.
 */
class InitialAvatarProvider implements AvatarProvider
{
    public function get(Model $record): string
    {
        $initial = e(mb_strtoupper(mb_substr((string) $record->getAttribute('name'), 0, 1)) ?: 'A');

        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64"><rect width="64" height="64" fill="#2f6cb4"/>'
            .'<text x="32" y="33" font-family="sans-serif" font-size="28" font-weight="600" fill="#fff" '
            .'text-anchor="middle" dominant-baseline="central">'.$initial.'</text></svg>';

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }
}
