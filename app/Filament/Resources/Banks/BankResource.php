<?php

namespace App\Filament\Resources\Banks;

use App\Filament\Concerns\ModuleResource;
use App\Filament\NavGroup;
use App\Filament\Resources\Banks\Pages\ManageBanks;
use App\Models\Bank;
use App\Models\Provider;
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

/** The banks providers choose from for their payout account. Only active banks show in the drop-down. */
class BankResource extends Resource
{
    use ModuleResource;

    protected static ?string $model = Bank::class;

    protected static string $permissionModule = 'settings';

    protected static string $langKey = 'banks';

    protected static string|\UnitEnum|null $navigationGroup = NavGroup::System;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-building-library';

    protected static ?int $navigationSort = 40;

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            TextInput::make('name_ar')->label(__('admin.fields.name_ar'))->required()->maxLength(100)->unique(ignoreRecord: true),
            TextInput::make('name_en')->label(__('admin.fields.name_en'))->required()->maxLength(100)->unique(ignoreRecord: true),
            Toggle::make('is_active')->label(__('admin.fields.is_active'))->default(true)->helperText(__('admin.banks.active_hint')),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort_order')
            ->reorderable('sort_order')
            ->paginated(false)
            ->columns([
                TextColumn::make('name_ar')->label(__('admin.fields.name_ar'))->searchable(),
                TextColumn::make('name_en')->label(__('admin.fields.name_en'))->searchable(),
                ToggleColumn::make('is_active')->label(__('admin.fields.is_active'))->disabled(fn () => ! static::canManage()),
            ])
            ->recordActions([
                EditAction::make()
                    // Providers keep the bank by its Arabic name: renaming the bank renames it for them too.
                    ->after(function (Bank $record): void {
                        // After the save getOriginal() already holds the new name: the earlier one is in getPrevious().
                        $old = $record->getPrevious()['name_ar'] ?? null;
                        if (filled($old) && $old !== $record->name_ar) {
                            Provider::withTrashed()->where('bank_name', $old)->update(['bank_name' => $record->name_ar]);
                        }
                    }),
                // A bank providers already chose is switched off, not deleted.
                DeleteAction::make()->before(function (Bank $record, DeleteAction $action): void {
                    $used = Provider::withTrashed()->where('bank_name', $record->name_ar)->count();
                    if ($used > 0) {
                        Notification::make()->danger()->persistent()->title(__('admin.banks.in_use', ['count' => $used]))->send();
                        $action->cancel();
                    }
                }),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageBanks::route('/')];
    }
}
