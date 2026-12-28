<?php

declare(strict_types=1);

namespace Capell\WordPressImporter\Enums;

/** Why a file of the old site did not come over. */
enum WordPressMediaFailure
{
    /** It did not answer. It may the next time. */
    case Unreachable;

    /** It is no picture, too large, refused or gone. Asking again changes nothing. */
    case Unusable;
}
