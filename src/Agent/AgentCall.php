<?php

declare(strict_types=1);

namespace LaravelAwsOps\Agent;

use Illuminate\Http\Request;

/**
 * A verified agent request: which console key signed it, the operator it
 * names, the scopes it may use (granted ∩ cap) and, when the console
 * signed one, the operator's step-up claim.
 */
final readonly class AgentCall
{
    public const string Attribute = 'ops_agent.call';

    /**
     * @param  list<Scope>  $scopes
     * @param  string  $requestSignatureMember  the request's ":b64:" signature, which the response signature covers
     * @param  ?StepUpClaim  $stepUp  the verified Ops-Step-Up claim, never newer than created and at most 300 s older
     */
    public function __construct(
        public TrustedConsole $console,
        public ?string $operator,
        public array $scopes,
        public string $requestSignatureMember,
        public ?StepUpClaim $stepUp = null,
    ) {}

    public function allows(Scope $scope): bool
    {
        return in_array($scope, $this->scopes, true);
    }

    public static function of(Request $request): ?self
    {
        $call = $request->attributes->get(self::Attribute);

        return $call instanceof self ? $call : null;
    }
}
