<?php

namespace App\Filament\Resources\Cities;

use App\Filament\Concerns\ModuleResource;
use App\Filament\NavGroup;
use App\Filament\Resources\Cities\Pages\ManageCities;
use App\Models\City;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;

class CityResource extends Resource
{
    use ModuleResource;

    protected static ?string $model = City::class;

    protected static string $permissionModule = 'sectors';

    /** Names and pictures shown in the app: the content team edits them too. */
    public static function canManage(): bool
    {
        return (bool) (auth()->user()?->can('sectors.manage') || auth()->user()?->can('content.manage'));
    }

    protected static string $langKey = 'cities';

    protected static string|\UnitEnum|null $navigationGroup = NavGroup::System;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-map-pin';

    protected static ?int $navigationSort = 33;

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            // One city, one row: a second "الرياض" would show twice in the app with nothing to tell them apart.
            TextInput::make('name_ar')->label(__('admin.fields.name_ar'))->required()->maxLength(255)->unique(ignoreRecord: true)
                ->validationMessages(['unique' => __('admin.cities.duplicate')]),
            TextInput::make('name_en')->label(__('admin.fields.name_en'))->required()->maxLength(255)->unique(ignoreRecord: true)
                ->validationMessages(['unique' => __('admin.cities.duplicate')]),
            TextInput::make('region')->label(__('admin.fields.region'))->maxLength(255),
            TextInput::make('sort_order')->label(__('admin.fields.sort_order'))->numeric()->default(0),
            TextInput::make('lat')->label(__('admin.fields.lat'))->numeric()->minValue(-90)->maxValue(90),
            TextInput::make('lng')->label(__('admin.fields.lng'))->numeric()->minValue(-180)->maxValue(180),
            Toggle::make('is_active')->label(__('admin.fields.is_active'))->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort_order')
            ->reorderable('sort_order')
            ->columns([
                TextColumn::make('name_ar')->label(__('admin.fields.name_ar'))->searchable(),
                TextColumn::make('name_en')->label(__('admin.fields.name_en'))->searchable(),
                TextColumn::make('region')->label(__('admin.fields.region'))->placeholder(fn () => __('admin.no_value')),
                TextColumn::make('venues_count')->label(__('admin.resources.venues.plural'))->counts('venues')->badge(),
                TextColumn::make('providers_count')->label(__('admin.resources.providers.plural'))->counts('providers')->badge()->color('gray'),
                ToggleColumn::make('is_active')->label(__('admin.fields.is_active'))->disabled(fn () => ! static::canManage()),
            ])
            ->recordActions([
                EditAction::make(),
                // A city in use is switched off, not deleted: deleting it would silently empty the city of its stores and providers.
                DeleteAction::make()->before(function (City $record, DeleteAction $action): void {
                    $venues = $record->venues()->withTrashed()->count();
                    $providers = $record->providers()->withTrashed()->count();

                    if ($venues + $providers > 0) {
                        Notification::make()->danger()->persistent()
                            ->title(__('admin.cities.in_use', ['venues' => $venues, 'providers' => $providers]))->send();
                        $action->cancel();
                    }
                }),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageCities::route('/')];
    }
}
