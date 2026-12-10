<?php

declare(strict_types=1);

namespace LaravelAwsOps\Fleet;

use LaravelAwsOps\Models\OpsApp;
use LaravelAwsOps\Remote\PreparedAgentRequest;

/**
 * A call to a registered app that FleetClient::prepare() allowed and
 * signed: the app's row as read fresh for this call, and the signed
 * request to dispatch and then hand to FleetClient::complete().
 */
final readonly class PreparedFleetCall
{
    public function __construct(
        public OpsApp $app,
        public PreparedAgentRequest $request,
    ) {}
}
