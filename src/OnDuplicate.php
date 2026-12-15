<?php

namespace Tekkenking\Sheetload;

enum OnDuplicate
{
    /** Keep the record that is already there. */
    case Skip;

    /** Write the sheet's values over it. */
    case Update;
}
