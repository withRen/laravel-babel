<?php

namespace App\Filament\Widgets;

use App\Models\Adresse;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;

/**
 * A11 : les pages (et livres) les plus partagées, c'est-à-dire ceux qui ont le plus de liens courts visités (V11).
 * Un lien masqué par la modération n'est pas compté. On classe par visites, puis par nombre de liens.
 */
class PagesPartageesTable extends TableWidget
{
    protected static ?string $heading = 'Pages les plus partagées';

    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => Adresse::query()
                ->whereHas('liensCourts', fn (Builder $q) => $q->whereNull('masque_le'))
                ->withCount(['liensCourts as nb_liens' => fn (Builder $q) => $q->whereNull('masque_le')])
                ->withSum(['liensCourts as nb_visites' => fn (Builder $q) => $q->whereNull('masque_le')], 'visites')
                ->orderByDesc('nb_visites')
                ->orderByDesc('nb_liens')
                ->orderBy('id')
                ->limit(10))
            ->columns([
                TextColumn::make('adresse')
                    ->label('Adresse')
                    ->state(fn (Adresse $a): string => $a->ecriture())
                    ->limit(40)
                    ->tooltip(fn (Adresse $a): string => $a->ecriture())
                    ->fontFamily('mono'),
                TextColumn::make('type')
                    ->label('Cible')
                    ->state(fn (Adresse $a): string => $a->estLivre() ? 'Livre' : 'Page'),
                TextColumn::make('nb_liens')->label('Liens courts'),
                TextColumn::make('nb_visites')->label('Visites')->default(0),
            ])
            ->paginated(false);
    }
}
