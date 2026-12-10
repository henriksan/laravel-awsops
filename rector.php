<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;

// Rector rejects missing paths, so only directories that exist are passed.
$paths = array_values(array_filter(
    array_map(
        static fn (string $directory): string => __DIR__.'/'.$directory,
        ['src', 'config', 'database', 'routes', 'tests'],
    ),
    is_dir(...),
));

return RectorConfig::configure()
    ->withPaths($paths)
    ->withPhpSets(php83: true)
    ->withPreparedSets(deadCode: true, codeQuality: true, typeDeclarations: true)
    ->withImportNames(removeUnusedImports: true);
