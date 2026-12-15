<?php

namespace Tekkenking\Sheetload;

/** The same file was sent before for the same import. */
class AlreadyUploaded extends SheetloadException
{
    public function __construct(public readonly SheetUpload $upload)
    {
        parent::__construct('This file was already uploaded on '.$upload->created_at?->toDayDateTimeString().' as "'.$upload->name.'".');
    }
}
