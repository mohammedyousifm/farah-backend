<?php

namespace App\Filament\Provider\Resources\Venues\Schemas;

use App\Filament\Provider\Resources\Venues\VenueResource;
use App\Filament\Support\Act;
use App\Models\Venue;
use App\Models\VenueHour;
use App\Services\AvailabilityService;
use App\Services\VenueService;
use Filament\Actions\Action;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\HtmlString;

/** Weekly working hours of a store: the editor, its state, the action that saves them and how they are shown. */
class VenueHours
{
    /**
     * Weekly working hours editor: one row per weekday (0 = Sunday), stored under the
     * "hours" state key as hours.<weekday>.{opens_at, closes_at, is_closed}.
     */
    public static function components(): array
    {
        $rows = [
            Text::make(__('provider.venues.hours_hint'))->columnSpanFull(),
            // Most stores keep the same hours all week: type them once on the first day, then copy.
            Actions::make([
                Action::make('copyHours')->label(__('provider.venues.copy_hours'))->icon('heroicon-o-document-duplicate')->color('gray')->link()
                    ->action(function (Get $get, Set $set) {
                        $first = (array) $get('hours.0');
                        foreach (range(1, 6) as $day) {
                            $set("hours.{$day}.is_closed", (bool) ($first['is_closed'] ?? false));
                            $set("hours.{$day}.opens_at", $first['opens_at'] ?? null);
                            $set("hours.{$day}.closes_at", $first['closes_at'] ?? null);
                        }
                    }),
            ])->columnSpanFull(),
        ];

        foreach (range(0, 6) as $day) {
            $rows[] = Fieldset::make(__("provider.days.{$day}"))->statePath("hours.{$day}")->columns(3)->schema([
                // The error names the day ("opens at (Thursday) is required"), not just "opens at".
                TimePicker::make('opens_at')->label(__('provider.fields.opens_at'))->seconds(false)->format('H:i')->default('10:00')
                    ->validationAttribute(__('provider.fields.opens_at').' ('.__("provider.days.{$day}").')')
                    ->disabled(fn (Get $get) => (bool) $get('is_closed'))
                    ->required(fn (Get $get) => ! $get('is_closed')),
                TimePicker::make('closes_at')->label(__('provider.fields.closes_at'))->seconds(false)->format('H:i')->default('00:00')
                    ->validationAttribute(__('provider.fields.closes_at').' ('.__("provider.days.{$day}").')')
                    ->disabled(fn (Get $get) => (bool) $get('is_closed'))
                    ->required(fn (Get $get) => ! $get('is_closed')),
                Toggle::make('is_closed')->label(__('provider.fields.is_closed'))->inline(false)->live()->default(false),
            ]);
        }

        return $rows;
    }

    /** Form state for components() from the stored rows (missing weekdays are closed). */
    public static function state(Venue $venue): array
    {
        $stored = $venue->hours()->get()->keyBy('weekday');

        return collect(range(0, 6))->mapWithKeys(function (int $day) use ($stored) {
            /** @var VenueHour|null $row */
            $row = $stored->get($day);

            return [$day => [
                // A day that never had hours opens with the usual ones, ready for the moment it is reopened.
                'opens_at' => $row?->opens() ?? '10:00',
                'closes_at' => $row?->closes() ?? '00:00',
                'is_closed' => ! $row || ! $row->isOpen(),
            ]];
        })->all();
    }

    /** Rows for VenueService::syncHours from the form state. */
    public static function rows(array $state): array
    {
        return collect(range(0, 6))->map(fn (int $day) => [
            'weekday' => $day,
            'opens_at' => filled($state[$day]['opens_at'] ?? null) ? substr((string) $state[$day]['opens_at'], 0, 5) : null,
            'closes_at' => filled($state[$day]['closes_at'] ?? null) ? substr((string) $state[$day]['closes_at'], 0, 5) : null,
            'is_closed' => (bool) ($state[$day]['is_closed'] ?? false),
        ])->all();
    }

    /** "10:00 - 02:00 (next day)" or "closed", one line per weekday. */
    public static function lines(Venue $venue): array
    {
        $stored = $venue->hours->keyBy('weekday');

        return collect(range(0, 6))->map(function (int $day) use ($stored) {
            /** @var VenueHour|null $row */
            $row = $stored->get($day);
            $label = __("provider.days.{$day}").': ';

            if (! $row || ! $row->isOpen()) {
                return $label.__('provider.venues.closed');
            }

            return $label.$row->opens().' - '.$row->closes()
                .($row->closes() <= $row->opens() ? ' ('.__('provider.venues.next_day').')' : '');
        })->all();
    }

    /** Working hours are saved on their own (VenueService::syncHours): no review needed, bookings are untouched. */
    public static function action(): Action
    {
        return Action::make('hours')->label(__('provider.venues.edit_hours'))->icon('heroicon-o-clock')->color('gray')
            ->visible(fn (Venue $record) => VenueResource::canEdit($record))
            ->modalWidth('3xl')
            ->modalDescription(__('provider.venues.steps.hours'))
            ->fillForm(fn (Venue $record) => ['hours' => VenueHours::state($record)])
            ->schema(VenueHours::components())
            ->action(function (Venue $record, array $data) {
                Act::run(
                    fn () => app(VenueService::class)->syncHours($record, VenueHours::rows((array) ($data['hours'] ?? []))),
                    __('provider.venues.hours_saved'),
                );
                VenueHours::warnOffGrid($record);
            });
    }

    /**
     * After the working hours changed: upcoming bookings that now fall outside them (or off the new slot grid)
     * stay valid and keep their time. The owner is told which ones, so nobody is surprised at the counter.
     */
    public static function warnOffGrid(Venue $venue): void
    {
        $bookings = app(AvailabilityService::class)->offGrid($venue->load('hours'));
        if ($bookings->isEmpty()) {
            return;
        }

        $tz = AvailabilityService::timezone();
        $lines = $bookings->take(5)->map(fn ($b) => $b->starts_at->timezone($tz)->format('Y-m-d H:i').' · '.$b->name.' · '.$b->code)->implode("\n");

        Notification::make()->warning()->persistent()
            ->title(__('store.venue.off_grid_title', ['count' => $bookings->count()]))
            ->body(new HtmlString(nl2br(e(__('store.venue.off_grid_body')."\n".$lines))))
            ->send();
    }
}
