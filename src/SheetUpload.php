<?php

namespace Tekkenking\Sheetload;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tekkenking\Sheetload\Events\FileQueued;

/**
 * One uploaded file: how far it is, what became of its rows and, when it stopped, why.
 *
 * @property int $id
 * @property string $import
 * @property string $name
 * @property string $status
 * @property int $rows_read
 * @property int $rows_added
 * @property int $rows_repeated
 * @property int $rows_checked
 * @property int $rows_bad
 * @property int|null $failed_row
 * @property string|null $failure
 * @property string|null $problems the path of the list of bad rows
 * @property array<string, mixed>|null $options
 */
class SheetUpload extends Model
{
    public const WAITING = 'waiting';
    public const CHECKING = 'checking';
    public const LOADING = 'loading';
    public const DONE = 'done';
    public const FAILED = 'failed';

    protected $guarded = [];

    protected $casts = [
        'options' => 'array', 'finished_at' => 'datetime', 'sheet' => 'integer', 'row' => 'integer', 'rows_read' => 'integer',
        'rows_added' => 'integer', 'rows_repeated' => 'integer', 'attempts' => 'integer', 'failed_row' => 'integer',
        'rows_checked' => 'integer', 'rows_bad' => 'integer', 'checked_at' => 'datetime',
    ];

    public function getConnectionName(): ?string
    {
        return config('sheetload.connection') ?? parent::getConnectionName();
    }

    /** Puts a failed file back in line. It is checked again if its import asks for that, and goes on after the last row that was saved. @throws SheetloadException when the file is gone */
    public function retry(): bool
    {
        if (! $this->newQuery()->whereKey($this->getKey())->where('status', self::FAILED)->exists()) {
            return false;
        }
        if (! $this->fileExists()) {
            throw new SheetloadException('The file is no longer kept on the server. Send it again.');
        }

        $queued = $this->newQuery()->whereKey($this->getKey())->where('status', self::FAILED)->update([
            'status' => self::WAITING, 'attempts' => 0, 'failed_row' => null, 'failure' => null, 'checked_at' => null,
        ]) === 1;

        if ($queued) {
            Tell::event(new FileQueued($this->refresh()));
        }

        return $queued;
    }

    /** The list of bad rows as a .csv file to download, or null when there is none. Who may have it is for the application to decide. */
    public function downloadProblems(): ?StreamedResponse
    {
        if ($this->problems === null || ! Storage::disk($this->disk)->exists($this->problems)) {
            return null;
        }

        $name = str_replace(['/', '\\'], '-', pathinfo($this->name, PATHINFO_FILENAME));

        return Storage::disk($this->disk)->download($this->problems, $name.' - problems.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function deleteProblems(): void
    {
        if ($this->problems !== null) {
            Storage::disk($this->disk)->delete($this->problems);
            static::withoutTimestamps(fn () => $this->update(['problems' => null]));      // the days until its file is deleted go on
        }
    }

    public function fileExists(): bool
    {
        return Storage::disk($this->disk)->exists($this->path);
    }
}
