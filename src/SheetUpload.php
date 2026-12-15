<?php

namespace Tekkenking\Sheetload;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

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
 * @property int|null $failed_row
 * @property string|null $failure
 * @property array<string, mixed>|null $options
 */
class SheetUpload extends Model
{
    public const WAITING = 'waiting';
    public const LOADING = 'loading';
    public const DONE = 'done';
    public const FAILED = 'failed';

    protected $guarded = [];

    protected $casts = [
        'options' => 'array', 'finished_at' => 'datetime', 'sheet' => 'integer', 'row' => 'integer', 'rows_read' => 'integer',
        'rows_added' => 'integer', 'rows_repeated' => 'integer', 'attempts' => 'integer', 'failed_row' => 'integer',
    ];

    public function getConnectionName(): ?string
    {
        return config('sheetload.connection') ?? parent::getConnectionName();
    }

    /** Puts a failed file back in line. It goes on after the last row that was saved. */
    public function retry(): bool
    {
        return $this->newQuery()->whereKey($this->getKey())->where('status', self::FAILED)->update([
            'status' => self::WAITING, 'attempts' => 0, 'failed_row' => null, 'failure' => null,
        ]) === 1 && $this->refresh();
    }

    public function fileExists(): bool
    {
        return Storage::disk($this->disk)->exists($this->path);
    }
}
