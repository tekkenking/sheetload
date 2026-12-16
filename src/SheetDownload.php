<?php

namespace Tekkenking\Sheetload;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tekkenking\Sheetload\Events\ExportQueued;

/**
 * One export: how far it is, and the file when it is ready.
 *
 * @property int $id
 * @property string $export
 * @property string $name
 * @property string $status
 * @property string|null $path the file, until it is deleted
 * @property int|null $rows_total records when it started
 * @property int $rows_read records gone through
 * @property int $rows_written
 * @property string|null $failure
 * @property array<string, mixed>|null $options
 */
class SheetDownload extends Model
{
    public const WAITING = 'waiting';
    public const WRITING = 'writing';
    public const DONE = 'done';
    public const FAILED = 'failed';

    protected $guarded = [];

    protected $casts = [
        'options' => 'array', 'finished_at' => 'datetime', 'rows_total' => 'integer', 'rows_read' => 'integer',
        'rows_written' => 'integer', 'attempts' => 'integer',
    ];

    public function getConnectionName(): ?string
    {
        return config('sheetload.connection') ?? parent::getConnectionName();
    }

    /** From 0 to 100. */
    public function percent(): int
    {
        return match (true) {
            $this->status === self::DONE => 100,
            ! $this->rows_total => 0,
            default => min(99, intdiv($this->rows_read * 100, $this->rows_total)),
        };
    }

    /** The file, or null while it is not ready and after it was deleted. Who may have it is for the application to decide. */
    public function download(): ?StreamedResponse
    {
        if ($this->status !== self::DONE || $this->path === null || ! Storage::disk($this->disk)->exists($this->path)) {
            return null;
        }

        return Storage::disk($this->disk)->download($this->path, str_replace(['/', '\\'], '-', $this->name), [
            'Content-Type' => str_ends_with($this->path, '.csv') ? 'text/csv; charset=UTF-8' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /** Puts a failed export back in line. It starts again from the first row. */
    public function retry(): bool
    {
        $queued = $this->newQuery()->whereKey($this->getKey())->where('status', self::FAILED)->update([
            'status' => self::WAITING, 'attempts' => 0, 'failure' => null,
        ]) === 1;

        if ($queued) {
            Tell::event(new ExportQueued($this->refresh()));
        }

        return $queued;
    }

    public function deleteFile(): void
    {
        if ($this->path !== null) {
            Storage::disk($this->disk)->delete($this->path);
            $this->update(['path' => null]);
        }
    }
}
