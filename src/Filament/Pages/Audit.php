<?php

declare(strict_types=1);

namespace LaravelAwsOps\Filament\Pages;

use BackedEnum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Audit\AuditStatus;
use LaravelAwsOps\Models\AuditEntry;

/**
 * The console's audit log, newest first: who did what, on which target,
 * with what outcome and step-up.
 */
class Audit extends OpsPage implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'ops::pages.table';

    protected static BackedEnum|string|null $navigationIcon = 'heroicon-o-clipboard-document-list';

    protected static ?string $title = 'Audit';

    protected static ?int $navigationSort = 90;

    public function table(Table $table): Table
    {
        return $table
            ->query(AuditEntry::query())
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('created_at')->label('When')->dateTime('Y-m-d H:i:s')->sortable(),
                TextColumn::make('user_email')->label('Operator')->searchable(),
                TextColumn::make('action')
                    ->badge()
                    ->formatStateUsing(static fn (string $state): string => AuditAction::tryFrom($state)?->label() ?? $state),
                TextColumn::make('target')->placeholder('—'),
                TextColumn::make('status')
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        AuditStatus::Refused->value, AuditStatus::Failed->value => 'danger',
                        AuditStatus::Pending->value => 'warning',
                        default => 'success',
                    }),
                TextColumn::make('step_up_method')->label('Step-up')->placeholder('—'),
                TextColumn::make('details')
                    ->formatStateUsing(static fn (mixed $state): string => is_array($state) ? (string) json_encode($state, JSON_UNESCAPED_SLASHES) : (is_scalar($state) ? (string) $state : ''))
                    ->limit(80)
                    ->placeholder('—'),
                TextColumn::make('ip')->label('IP')->toggleable(),
            ])
            ->filters([
                SelectFilter::make('action')->options(collect(AuditAction::cases())->mapWithKeys(
                    static fn (AuditAction $action): array => [$action->value => $action->label()],
                )->all()),
                SelectFilter::make('status')->options(collect(AuditStatus::cases())->mapWithKeys(
                    static fn (AuditStatus $status): array => [$status->value => $status->value],
                )->all()),
            ])
            ->recordActions([])
            ->toolbarActions([]);
    }
}
