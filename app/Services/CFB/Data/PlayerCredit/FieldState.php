<?php

namespace App\Services\CFB\Data\PlayerCredit;

enum FieldState: string
{
    case Observed = 'observed';
    case Corrected = 'corrected';
    case Retired = 'retired';
    case Unavailable = 'unavailable';
}
