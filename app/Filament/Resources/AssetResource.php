<?php

namespace App\Filament\Resources;

use App\Enums\HeroClass;
use App\Filament\Resources\AssetResource\Pages;
use App\Models\Asset;
use Filament\Actions;
use Filament\Forms;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class AssetResource extends Resource
{
    protected static ?string $model = Asset::class;

    protected static \BackedEnum|string|null $navigationIcon  = 'heroicon-o-beaker';
    protected static ?string $navigationLabel = 'Расходники';
    protected static \UnitEnum|string|null $navigationGroup = 'Справочники';
    protected static ?int    $navigationSort  = 10;

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('id')
                    ->label('ID')
                    ->sortable(),

                Tables\Columns\TextColumn::make('title')
                    ->label('Название')
                    ->searchable()
                    ->limit(40),

                Tables\Columns\TextColumn::make('normalized_title')
                    ->label('Нормализовано')
                    ->limit(40)
                    ->color('gray'),

                Tables\Columns\TextColumn::make('type')
                    ->label('Тип')
                    ->badge()
                    ->color('info')
                    ->default('—'),

                Tables\Columns\TextColumn::make('subtype')
                    ->label('Подтип')
                    ->default('—'),

                Tables\Columns\TextColumn::make('grade')
                    ->label('Грейд')
                    ->badge()
                    ->default('—'),

                Tables\Columns\TextColumn::make('hero_class')
                    ->label('Класс')
                    ->badge()
                    ->color('primary')
                    ->formatStateUsing(fn (?string $state) => HeroClass::displayFor($state)),

                Tables\Columns\IconColumn::make('is_event')
                    ->label('Ивент')
                    ->boolean()
                    ->trueColor('warning')
                    ->falseColor('gray'),

                Tables\Columns\TextColumn::make('use_command')
                    ->label('Команда')
                    ->limit(30)
                    ->default('—')
                    ->toggleable(),

                Tables\Columns\TextColumn::make('status')
                    ->label('Статус')
                    ->badge()
                    ->color(fn (string $state) => match ($state) {
                        'ok'    => 'success',
                        'empty' => 'gray',
                        'error' => 'danger',
                        default => 'warning',
                    }),

                Tables\Columns\TextColumn::make('listings_count')
                    ->label('Объявлений')
                    ->counts('listings')
                    ->sortable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('type')
                    ->label('Тип')
                    ->options(fn () =>
                        Asset::whereNotNull('type')
                            ->distinct()
                            ->pluck('type', 'type')
                    ),

                Tables\Filters\SelectFilter::make('grade')
                    ->label('Грейд')
                    ->options(['I' => 'I', 'II' => 'II', 'III' => 'III', 'III+' => 'III+', 'IV' => 'IV', 'IV+' => 'IV+']),

                Tables\Filters\SelectFilter::make('status')
                    ->label('Статус')
                    ->options([
                        'ok'      => 'OK',
                        'empty'   => 'Пусто',
                        'error'   => 'Ошибка',
                        'process' => 'В обработке',
                    ]),

                Tables\Filters\SelectFilter::make('hero_class')
                    ->label('Класс')
                    ->options(HeroClass::options()),

                Tables\Filters\TernaryFilter::make('is_event')
                    ->label('Ивент')
                    ->placeholder('Все')
                    ->trueLabel('Только ивентовые')
                    ->falseLabel('Без ивентовых'),

                Tables\Filters\TernaryFilter::make('has_use_command')
                    ->label('Команда использования')
                    ->placeholder('Все')
                    ->trueLabel('Есть команда')
                    ->falseLabel('Без команды')
                    ->queries(
                        true: fn ($query) => $query->whereNotNull('use_command')->where('use_command', '<>', ''),
                        false: fn ($query) => $query->where(fn ($q) => $q->whereNull('use_command')->orWhere('use_command', '')),
                        blank: fn ($query) => $query,
                    ),

                Tables\Filters\Filter::make('no_type')
                    ->label('Без типа')
                    ->query(fn ($query) => $query->whereNull('type')),
            ])
            ->defaultSort('title')
            ->actions([
                Actions\EditAction::make(),
            ])
            ->bulkActions([
                Actions\DeleteBulkAction::make(),
            ]);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Основное')->schema([
                Forms\Components\TextInput::make('title')
                    ->label('Название')
                    ->required()
                    ->maxLength(255),

                Forms\Components\TextInput::make('normalized_title')
                    ->label('Нормализованное название')
                    ->maxLength(255),

                Forms\Components\TextInput::make('type')
                    ->label('Тип')
                    ->maxLength(50),

                Forms\Components\TextInput::make('subtype')
                    ->label('Подтип')
                    ->maxLength(50),

                Forms\Components\Select::make('grade')
                    ->label('Грейд')
                    ->options(['I' => 'I', 'II' => 'II', 'III' => 'III', 'III+' => 'III+', 'IV' => 'IV', 'IV+' => 'IV+'])
                    ->placeholder('Без грейда'),

                Forms\Components\Select::make('hero_class')
                    ->label('Класс героя')
                    ->options(HeroClass::options())
                    ->placeholder('Без класса'),

                Forms\Components\Toggle::make('is_event')
                    ->label('Ивентовый предмет')
                    ->default(false),

                Forms\Components\Select::make('status')
                    ->label('Статус')
                    ->options([
                        'ok'      => 'OK',
                        'empty'   => 'Пусто',
                        'error'   => 'Ошибка',
                        'process' => 'В обработке',
                    ])
                    ->default('ok')
                    ->required(),
            ])->columns(2),

            Section::make('Описание')->schema([
                Forms\Components\Textarea::make('description')
                    ->label('Описание')
                    ->rows(4),

                Forms\Components\TextInput::make('use_command')
                    ->label('Команда для использования')
                    ->maxLength(255),
            ]),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListAssets::route('/'),
            'edit'  => Pages\EditAsset::route('/{record}/edit'),
        ];
    }
}
