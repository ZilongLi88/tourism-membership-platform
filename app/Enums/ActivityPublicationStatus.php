<?php

namespace App\Enums;

enum ActivityPublicationStatus: string
{
    case Draft = 'Draft';
    case Published = 'Published';
    case Cancelled = 'Cancelled';
    case Archived = 'Archived';
}
