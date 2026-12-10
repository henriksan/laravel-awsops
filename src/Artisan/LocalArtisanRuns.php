<?php

declare(strict_types=1);

namespace LaravelAwsOps\Artisan;

use Illuminate\Database\Eloquent\Collection;
use LaravelAwsOps\Models\ArtisanRun;

/**
 * Artisan runs on this console's own app: queued against the console
 * allow-list (ops.console.artisan.allowed), run by RunArtisanCommand on a
 * worker, which settles the pending audit row.
 */
final class LocalArtisanRuns
{
    public const int HistoryLimit = 25;

    /**
     * @param  int  $auditEntryId  the pending audit row the run settles
     */
    public function start(ArtisanCommandLine $command, ?string $userId, ?string $userName, int $auditEntryId): ArtisanRun
    {
        $run = ArtisanRun::query()->create([
            'user_id' => $userId,
            'user_email' => $userName === null ? null : mb_substr($userName, 0, 255),
            'command_line' => $command->display(),
            'status' => ArtisanRunStatus::Queued,
        ]);

        RunArtisanCommand::dispatch($run->id, $auditEntryId);

        return $run;
    }

    /**
     * The latest runs, newest first.
     *
     * @return Collection<int, ArtisanRun>
     */
    public function latest(int $limit = self::HistoryLimit): Collection
    {
        return ArtisanRun::query()->latest('id')->limit($limit)->get();
    }

    public function find(int $id): ?ArtisanRun
    {
        return ArtisanRun::query()->find($id);
    }
}
