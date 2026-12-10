<?php

declare(strict_types=1);

namespace LaravelAwsOps\Secrets;

use LaravelAwsOps\Actions\ActionResult;

/**
 * What a Secrets page change did (ActionResult) and, when it succeeded, the
 * secret's new VersionId: the page's next change is guarded by it.
 */
final readonly class SecretChange
{
    public function __construct(
        public ActionResult $result,
        public ?string $versionId = null,
    ) {}
}
