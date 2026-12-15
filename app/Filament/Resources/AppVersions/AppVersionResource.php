<?php

namespace App\Filament\Resources\AppVersions;

use App\Filament\Concerns\ModuleResource;
use App\Filament\NavGroup;
use App\Filament\Resources\AppVersions\Pages\ManageAppVersions;
use App\Models\AppVersion;
use App\Models\AuditLog;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * The app versions per platform: the newest one in the store and the oldest one still accepted.
 * Raising "min_supported" makes every older app show its update screen at once, so the form says so.
 */
class AppVersionResource extends Resource
{
    use ModuleResource;

    protected static ?string $model = AppVersion::class;

    protected static string $permissionModule = 'settings';

    protected static string $langKey = 'app_versions';

    protected static string|\UnitEnum|null $navigationGroup = NavGroup::System;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-arrow-up-circle';

    protected static ?int $navigationSort = 11;

    protected static bool $isGloballySearchable = false;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function form(Schema $schema): Schema
    {
        $version = fn (string $name) => TextInput::make($name)->label(__('admin.app_versions.'.$name))
            ->required()->maxLength(24)->regex(AppVersion::FORMAT)
            ->validationMessages(['regex' => __('admin.app_versions.format')]);

        return $schema->columns(2)->components([
            $version('latest')->helperText(__('admin.app_versions.latest_hint')),
            // Above "latest" nobody could ever pass: every phone would be asked for a version that does not exist.
            $version('min_supported')->helperText(__('admin.app_versions.min_supported_hint'))
                ->rule(fn ($get) => function (string $attribute, $value, \Closure $fail) use ($get): void {
                    if (preg_match(AppVersion::FORMAT, (string) $get('latest')) && version_compare((string) $value, (string) $get('latest'), '>')) {
                        $fail(__('admin.app_versions.above_latest'));
                    }
                }),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->paginated(false)
            ->columns([
                TextColumn::make('platform')->label(__('admin.app_versions.platform'))->weight('bold')
                    ->formatStateUsing(fn (string $state) => __('admin.app_versions.platforms.'.$state)),
                TextColumn::make('latest')->label(__('admin.app_versions.latest')),
                TextColumn::make('min_supported')->label(__('admin.app_versions.min_supported'))->badge()
                    ->color(fn (AppVersion $record) => $record->min_supported === $record->latest ? 'warning' : 'gray'),
                TextColumn::make('latest_since')->label(__('admin.app_versions.latest_since'))->since(),
                TextColumn::make('updated_at')->label(__('admin.app_versions.updated_at'))->since(),
            ])
            ->recordActions([
                EditAction::make()->modalHeading(fn (AppVersion $record) => __('admin.app_versions.platforms.'.$record->platform))
                    ->after(function (AppVersion $record): void {
                        $changed = array_intersect_key($record->getChanges(), ['latest' => 1, 'min_supported' => 1]);

                        if ($changed !== []) {
                            AuditLog::record('app_version.updated', null,
                                ['platform' => $record->platform] + array_intersect_key($record->getPrevious(), $changed),
                                ['platform' => $record->platform] + $changed);
                        }
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageAppVersions::route('/')];
    }
}
