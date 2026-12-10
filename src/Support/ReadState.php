<?php

declare(strict_types=1);

namespace LaravelAwsOps\Support;

enum ReadState: string
{
    case Ok = 'ok';

    /** The AWS credentials (or Redis) refused: they lack the right. */
    case NotPermitted = 'not_permitted';

    /** Anything else: no credentials, a timeout, a missing resource. */
    case Unavailable = 'unavailable';
}
