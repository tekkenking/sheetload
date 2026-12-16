<?php

namespace Tekkenking\Sheetload;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tekkenking\Sheetload\Events\ExportQueued;
use Tekkenking\Sheetload\Events\FileQueued;

class Sheetload
{
    /**
     * Puts a file in line and returns at once; the scheduled command loads it.
     *
     * @param  UploadedFile|string  $file  what a form sent, or a path on this server
     * @param  class-string<SheetImport>  $import
     * @param  array<string, mixed>  $options  kept on the upload for the import to read, e.g. ['user_id' => 5]
     * @param  bool  $again  take the file even if the same one was sent before
     *
     * @throws AlreadyUploaded
     */
    public static function queue(UploadedFile|string $file, string $import, array $options = [], bool $again = false): SheetUpload
    {
        if (! is_subclass_of($import, SheetImport::class)) {
            throw new SheetloadException($import.' must extend '.SheetImport::class.'.');
        }

        $path = $file instanceof UploadedFile ? $file->getRealPath() : $file;
        $name = $file instanceof UploadedFile ? $file->getClientOriginalName() : basename($file);

        if (! $path || ! is_file($path)) {
            throw new SheetloadException('The file is not there.');
        }
        $type = FileType::of($path, $name);

        $fingerprint = hash('sha256', $import.'|'.hash_file('sha256', $path).($again ? '|'.Str::uuid() : ''));
        if ($before = SheetUpload::where('fingerprint', $fingerprint)->first()) {
            return self::bringBack($before, $path);
        }

        $disk = config('sheetload.disk');
        $stored = trim(config('sheetload.folder'), '/').'/'.Str::uuid().'.'.$type->value;
        $stream = fopen($path, 'r');
        $kept = Storage::disk($disk)->put($stored, $stream);
        if (is_resource($stream)) {
            fclose($stream);
        }
        if (! $kept) {
            throw new SheetloadException('The file could not be kept on the server.');
        }

        try {
            $upload = SheetUpload::create([
                'import' => $import, 'name' => Str::limit($name, 250, ''), 'disk' => $disk, 'path' => $stored,
                'fingerprint' => $fingerprint, 'options' => $options ?: null, 'status' => SheetUpload::WAITING,
            ])->refresh();
        } catch (UniqueConstraintViolationException) {      // sent twice in the same moment
            Storage::disk($disk)->delete($stored);

            throw new AlreadyUploaded(SheetUpload::where('fingerprint', $fingerprint)->firstOrFail());
        }
        Tell::event(new FileQueued($upload));

        return $upload;
    }

    /**
     * Puts an export in line and returns at once; the scheduled command writes the file.
     *
     * @param  class-string<SheetExport>  $export
     * @param  string  $name  what the person gets, e.g. "Payments.xlsx" or "Payments.csv": the ending decides the kind
     * @param  array<string, mixed>  $options  kept on the download for the export to read, e.g. ['user_id' => 5]
     */
    public static function export(string $export, string $name, array $options = []): SheetDownload
    {
        if (! is_subclass_of($export, SheetExport::class)) {
            throw new SheetloadException($export.' must extend '.SheetExport::class.'.');
        }

        $type = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (! in_array($type, ['xlsx', 'csv'], true)) {
            throw new SheetloadException('An export is an .xlsx or a .csv file: "'.$name.'" ends in neither.');
        }

        $download = SheetDownload::create([
            'export' => $export, 'name' => Str::limit(pathinfo($name, PATHINFO_FILENAME), 240, '').'.'.$type, 'disk' => config('sheetload.disk'),
            'options' => $options ?: null, 'status' => SheetDownload::WAITING,
        ])->refresh();
        Tell::event(new ExportQueued($download));

        return $download;
    }

    /** The same file again. It is only wanted when loading it failed and it is no longer kept: then it goes on where it was. */
    private static function bringBack(SheetUpload $before, string $path): SheetUpload
    {
        if ($before->status !== SheetUpload::FAILED || $before->fileExists()) {
            throw new AlreadyUploaded($before);
        }

        $stream = fopen($path, 'r');
        $kept = Storage::disk($before->disk)->put($before->path, $stream);
        if (is_resource($stream)) {
            fclose($stream);
        }
        if (! $kept) {
            throw new SheetloadException('The file could not be kept on the server.');
        }

        return $before->retry() ? $before : throw new AlreadyUploaded($before);
    }
}
