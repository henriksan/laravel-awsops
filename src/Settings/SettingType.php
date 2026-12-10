<?php

declare(strict_types=1);

namespace LaravelAwsOps\Settings;

/** How a setting is entered on the Settings page and stored. */
enum SettingType: string
{
    /** One line of text, checked by the definition's pattern. */
    case Text = 'text';

    /** true or false. */
    case Bool = 'bool';

    /** A share from 0 to 1. */
    case Ratio = 'ratio';

    /** A whole number between the definition's bounds. */
    case Integer = 'integer';

    /** Comma- or newline-separated entries, each checked by the pattern. */
    case List = 'list';

    /** One of the definition's options, or none. */
    case Choice = 'choice';

    /** Any of the definition's options. */
    case Subset = 'subset';
}
