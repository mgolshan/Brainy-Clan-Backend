<?php

namespace App\Filament\Resources\Families\RelationManagers;

use App\Filament\Support\StaffAccess;
use App\Modules\Family\Actions\TurnOffSharedDevice;
use App\Modules\Family\Models\SharedDevice;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Read-only list of the family's shared devices ("Family device"; docs/API.md "Shared devices and
 * profile PINs"). Admin staff can turn one off (same Action as the app): its key stops working and
 * every profile signed in on it is signed out. Never shows device keys.
 */
class SharedDevicesRelationManager extends RelationManager
{
    protected static string $relationship = 'sharedDevices';

    protected static ?string $title = 'Family devices';

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->modifyQueryUsing(fn (Builder $query) => $query->with('createdBy'))
            ->defaultSort('id')
            ->columns([
                TextColumn::make('name'),
                TextColumn::make('platform')->badge(),
                TextColumn::make('createdBy.nickname')->label('Turned on by')->placeholder('—'),
                TextColumn::make('created_at')->dateTime(),
                TextColumn::make('last_switch_at')->label('Last switch')->dateTime()->placeholder('never'),
            ])
            ->recordActions([
                Action::make('turnOff')
                    ->label('Turn off')
                    ->color('danger')
                    ->icon(Heroicon::OutlinedPower)
                    ->requiresConfirmation()
                    ->modalDescription('The device goes back to the welcome screen and everyone signed in on it is signed out.')
                    ->authorize(fn (): bool => StaffAccess::isAdmin())
                    ->action(function (SharedDevice $record): void {
                        app(TurnOffSharedDevice::class)->handle($record);
                        Notification::make()->title('Family device turned off')->success()->send();
                    }),
            ]);
    }
}
