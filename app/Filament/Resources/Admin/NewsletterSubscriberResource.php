<?php

namespace App\Filament\Resources\Admin;

use App\Filament\Resources\Admin\NewsletterSubscriberResource\Pages\ListNewsletterSubscribers;
use App\Filament\Resources\BaseResource;
use App\Models\Subscriber;
use Filament\Facades\Filament;
use Filament\Tables\Actions\DeleteAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class NewsletterSubscriberResource extends BaseResource
{
    protected static ?string $model = Subscriber::class;

    protected static ?string $slug = 'newsletter';

    protected static ?string $navigationLabel = 'Newsletter';

    protected static ?string $modelLabel = 'Newsletter-Abonnent';

    protected static ?string $pluralModelLabel = 'Newsletter-Abonnenten';

    protected static ?string $navigationIcon = 'heroicon-o-envelope';

    public static function canViewAny(): bool
    {
        return Filament::getCurrentPanel()?->getId() === 'admin'
            && Filament::auth()->user()?->isAdmin() === true;
    }

    public static function canDelete(\Illuminate\Database\Eloquent\Model $record): bool
    {
        return static::canViewAny() && parent::canDelete($record);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('email')->label('E-Mail')->searchable()->sortable(),
                TextColumn::make('salutation')->label('Anrede'),
                TextColumn::make('first_name')->label('Vorname')->searchable(),
                TextColumn::make('last_name')->label('Nachname')->searchable(),
                TextColumn::make('company.name')->label('Unternehmen')->searchable(),
                IconColumn::make('confirmed')->label('Bestätigt')
                    ->state(fn (Subscriber $record): bool => $record->activated_at !== null)
                    ->boolean(),
                TextColumn::make('created_at')->label('Angemeldet am')->dateTime('d.m.Y H:i')->sortable(),
                TextColumn::make('activated_at')->label('Bestätigt am')->dateTime('d.m.Y H:i')->sortable(),
            ])
            ->filters([
                TernaryFilter::make('activated_at')->label('Bestätigt')->nullable(),
            ])
            ->actions([
                DeleteAction::make()->label('Löschen'),
            ])
            ->defaultSort('created_at', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => ListNewsletterSubscribers::route('/')];
    }
}
