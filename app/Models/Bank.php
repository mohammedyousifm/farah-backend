<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A bank a provider can choose for payouts. Added and switched on or off in the admin dashboard.
 *
 * @property int $id
 * @property string $name_ar
 * @property string $name_en
 * @property bool $is_active
 * @property int $sort_order
 */
class Bank extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /**
     * The drop-down of banks: the active ones, named in the current language, keyed by the Arabic name (what
     * providers.bank_name stores). A name saved earlier that is not in the list (typed by hand before the list
     * existed, or a bank switched off since) stays selectable, so opening the form never loses it.
     *
     * @return array<string, string>
     */
    public static function options(?string $current = null): array
    {
        $label = app()->getLocale() === 'en' ? 'name_en' : 'name_ar';
        $options = static::where('is_active', true)->orderBy('sort_order')->orderBy('id')->pluck($label, 'name_ar')->all();

        if (filled($current) && ! array_key_exists($current, $options)) {
            $options[$current] = static::where('name_ar', $current)->value($label) ?? $current;
        }

        return $options;
    }
}
