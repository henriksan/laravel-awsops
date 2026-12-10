<?php

declare(strict_types=1);

namespace LaravelAwsOps\Fleet;

use Illuminate\Http\Client\ConnectionException;
use LaravelAwsOps\Actions\ActionResult;
use LaravelAwsOps\Agent\Scope;
use LaravelAwsOps\Audit\AuditAction;
use LaravelAwsOps\Aws\AwsApps;
use LaravelAwsOps\Console\ConsolePermission;
use LaravelAwsOps\Models\OpsApp;
use LaravelAwsOps\Remote\AgentClient;
use LaravelAwsOps\Remote\AgentReply;
use LaravelAwsOps\Remote\UntrustedAgentResponse;
use LaravelAwsOps\Signing\AppKeys;
use LaravelAwsOps\Signing\KeyPair;
use RuntimeException;

/**
 * The console's fleet registry: this console as "self" (built in memory,
 * never stored) and the paired apps in ops.tables.apps.
 *
 * add() pairs an app through the one-time code ops:pair printed there and
 * pins the key it answers with; updateScopes() changes what the console
 * may send it; remove() unpairs it on the app (best effort) and drops the
 * row. Each write needs the Fleet permission and a fresh step-up and is
 * audited through FleetWrites. check() is a read: a signed v1/health.
 *
 * The pairing code goes only to the app: it is never stored, audited,
 * logged or put in a message.
 */
final class AppRegistry
{
    public const string SelfKeyTaken = 'self is this console; choose another key.';

    public const string SelfNotWritable = 'self is this console: it is not paired, re-scoped or removed here.';

    private const string EnvironmentPattern = '/\A[a-z0-9][a-z0-9_-]{0,31}\z/';

    private const string CodePattern = '/\A[A-Za-z0-9]{10}\z/';

    public const string AwsNamePattern = '/\A[A-Za-z0-9_-]{1,255}\z/';

    public const string LogGroupPattern = '/\A[A-Za-z0-9_\-\/.#]{1,512}\z/';

    private const string QueuePattern = '/\A[A-Za-z0-9_:.\-]{1,255}\z/';

    private const int MaxAwsItems = 20;

    private const int MaxNameLength = 100;

    public function __construct(
        private readonly FleetWrites $writes,
        private readonly AgentClient $agents,
        private readonly FleetClient $fleet,
        private readonly AppKeys $keys,
    ) {}

    /** This console, as the registry lists it: unsaved, status Local. */
    public function selfEntry(): OpsApp
    {
        try {
            $keyId = $this->keys->current()?->keyId();
        } catch (RuntimeException) {
            $keyId = null;
        }

        $self = new OpsApp;
        $self->forceFill([
            'key' => OpsApp::SelfKey,
            'name' => (string) config('app.name'),
            'base_url' => null,
            'environment' => (string) app()->environment(),
            'status' => AppStatus::Local,
            'agent_key_id' => $keyId,
            'scopes' => array_map(static fn (Scope $scope): string => $scope->value, Scope::cases()),
        ]);

        return $self;
    }

    /**
     * Self first, then the registered apps by key.
     *
     * @return list<OpsApp>
     */
    public function entries(): array
    {
        return [$this->selfEntry(), ...OpsApp::query()->orderBy('key')->get()->all()];
    }

    public function find(string $key): ?OpsApp
    {
        if ($key === OpsApp::SelfKey) {
            return $this->selfEntry();
        }

        return OpsApp::query()->where('key', $key)->first();
    }

    /** What is wrong with the app to add, or null. Never names a value. */
    public function problem(NewApp $app): ?string
    {
        return match (true) {
            preg_match(AwsApps::IdPattern, $app->key) !== 1 => 'An app key is lower-case letters, digits, - and _, at most 40 characters.',
            $app->key === OpsApp::SelfKey => self::SelfKeyTaken,
            in_array($app->key, OpsApp::RouteReservedKeys, true) => "{$app->key} is reserved by the console's URLs; choose another key.",
            OpsApp::query()->where('key', $app->key)->exists() => "There is already an app {$app->key}.",
            $app->name === '' || mb_strlen($app->name) > self::MaxNameLength || preg_match('/\p{Cc}/u', $app->name) !== 0 => 'A name is 1–100 characters.',
            preg_match(self::EnvironmentPattern, $app->environment) !== 1 => 'An environment is lower-case letters, digits, - and _ (e.g. production).',
            default => AgentUrl::problem(AgentUrl::normalize($app->baseUrl)) ?? self::awsProblem($app),
        };
    }

    /**
     * Pair an app: send it the one-time code, pin the key it answers with.
     */
    public function add(NewApp $app, #[\SensitiveParameter] string $code): ActionResult
    {
        $consoleKeyId = $this->consoleKeyId();
        $scopes = self::scopeValues($app->scopes);

        return $this->writes->perform(AuditAction::FleetAppAdded, $app->key, [
            'base_url' => self::auditUrl($app->baseUrl),
            'environment' => $app->environment,
            'scopes' => $scopes,
            'console_key_id' => $consoleKeyId,
        ],
            check: function () use ($app, $code): ?string {
                $problem = $this->problem($app);

                if ($problem !== null) {
                    return $problem;
                }

                if (preg_match(self::CodePattern, self::compact($code)) !== 1) {
                    return 'A pairing code is the 10 letters and digits php artisan ops:pair printed.';
                }

                return $this->consoleKeyProblem();
            },
            write: fn (): ActionResult => $this->pair($app, $code, $scopes),
        );
    }

    /**
     * The URL as the audit log may hold it. A valid URL has no
     * credentials, query or fragment and is kept as normalized. A refused
     * one loses everything up to its last @ and from its first ? or #, so
     * a password the URL parser cannot read (one holding /, ? or #) never
     * reaches the append-only audit table either.
     */
    private static function auditUrl(string $url): string
    {
        $url = AgentUrl::normalize($url);

        if (AgentUrl::problem($url) === null) {
            return $url;
        }

        $at = strrpos($url, '@');
        $url = $at === false ? $url : substr($url, $at + 1);

        return rtrim((string) preg_replace('~[?#].*$~s', '', $url), '/');
    }

    /**
     * @param  array<array-key, mixed>  $scopes  unknown names are dropped
     */
    public function updateScopes(string $key, array $scopes): ActionResult
    {
        $row = $this->find($key);
        $before = $row === null ? [] : self::scopeValues($row->scopes);
        $after = self::scopeValues($scopes);

        return $this->writes->perform(AuditAction::FleetAppScopesChanged, $key, ['before' => $before, 'after' => $after],
            check: fn (): ?string => self::rowProblem($row, $key),
            write: function () use ($row, $key, $after): ActionResult {
                /** @var OpsApp $row */
                $row->scopes = $after;
                $row->updated_by = $this->writes->operatorName();
                $row->save();

                $list = $after === [] ? 'none' : implode(', ', $after);

                return ActionResult::succeeded("Scopes of {$key}: {$list}. The app's own ops.agent.scopes still caps them.");
            },
        );
    }

    /**
     * Unpair the app on its side (best effort) and drop its row.
     */
    public function remove(string $key): ActionResult
    {
        $row = $this->find($key);

        return $this->writes->perform(AuditAction::FleetAppRemoved, $key, [
            'agent_key_id' => $row?->agent_key_id,
            'status' => $row?->status?->value,
        ],
            check: fn (): ?string => self::rowProblem($row, $key),
            write: function () use ($row, $key): ActionResult {
                /** @var OpsApp $row */
                $why = $this->tellUnpair($row);
                $row->delete();

                if ($why === null) {
                    return ActionResult::succeeded("Removed {$key}; the app no longer trusts this console.");
                }

                $consoleKeyId = $this->consoleKeyId() ?? '<this console\'s key id>';

                return ActionResult::succeeded("Removed {$key} from the registry. The app was not told ({$why}); on the app, run: php artisan ops:unpair {$consoleKeyId}");
            },
        );
    }

    /**
     * A signed v1/health to the app: a read, so View, no step-up, no audit.
     */
    public function check(string $key): ActionResult
    {
        if (! ConsolePermission::View->grantedTo()) {
            return ActionResult::refused('This needs the '.(ConsolePermission::View->ability() ?? 'view').' permission.');
        }

        $row = $this->find($key);

        if ($row === null) {
            return ActionResult::failed("There is no app {$key}.");
        }

        if ($row->isSelf()) {
            return ActionResult::succeeded('This console is local.');
        }

        try {
            $reply = $this->fleet->send($row, Scope::Read, 'GET', 'v1/health');
        } catch (FleetCallRefused $e) {
            return ActionResult::failed($e->getMessage());
        } catch (UntrustedAgentResponse $e) {
            return ActionResult::failed("{$key}'s answer could not be trusted ({$e->reason}).");
        } catch (ConnectionException) {
            return ActionResult::failed("Could not reach {$key}.");
        } catch (RuntimeException $e) {
            return ActionResult::failed($e->getMessage());
        }

        return $reply->successful()
            ? ActionResult::succeeded("{$key} answered, signed by its pinned key.")
            : ActionResult::failed("{$key} answered with status {$reply->status}.");
    }

    /**
     * @param  list<string>  $scopes
     */
    private function pair(NewApp $app, #[\SensitiveParameter] string $code, array $scopes): ActionResult
    {
        try {
            $reply = $this->agents->pair(AgentUrl::normalize($app->baseUrl), $code, $this->writes->operatorName());
        } catch (UntrustedAgentResponse $e) {
            return ActionResult::failed(self::pairFailure($e));
        } catch (ConnectionException) {
            return ActionResult::failed('Could not reach the app.');
        }

        if (! $reply->successful()) {
            return ActionResult::failed(self::replyMessage($reply));
        }

        $consoleKeyId = $this->consoleKeyId();

        if ($consoleKeyId !== null && hash_equals($consoleKeyId, $reply->agentKeyId)) {
            return ActionResult::failed("That URL answers with this console's own key: it is this console, already listed as self.");
        }

        $existing = OpsApp::query()->where('agent_key_id', $reply->agentKeyId)->value('key');

        if (is_string($existing)) {
            return ActionResult::failed("That app is already registered as {$existing}.");
        }

        $data = is_array($reply->body['data'] ?? null) ? $reply->body['data'] : [];
        $operator = $this->writes->operatorName();

        OpsApp::query()->create([
            'key' => $app->key,
            'name' => $app->name,
            'base_url' => AgentUrl::normalize($app->baseUrl),
            'environment' => $app->environment,
            'agent_public_key' => (string) ($data['public_key'] ?? ''),
            'agent_key_id' => $reply->agentKeyId,
            'scopes' => $scopes,
            'aws_cluster' => $app->awsCluster,
            'aws_services' => $app->awsServices,
            'aws_log_groups' => $app->awsLogGroups,
            'aws_queues' => $app->awsQueues,
            'aws_role_arn' => $app->awsRoleArn,
            'status' => AppStatus::Trusted,
            'last_seen_at' => now(),
            'created_by' => $operator,
            'updated_by' => $operator,
        ]);

        return ActionResult::succeeded("Paired {$app->name} ({$app->key}). Compare fingerprints: the app's is {$reply->agentKeyId} (php artisan ops:pair printed it); this console's is {$consoleKeyId} (php artisan ops:pair --list on the app shows it).");
    }

    /** Null when the app confirmed the unpairing, else a short reason. */
    private function tellUnpair(OpsApp $row): ?string
    {
        try {
            $reply = $this->fleet->send($row, null, 'POST', 'v1/pairing/unpair', json: [], operator: $this->writes->operatorName());
        } catch (FleetCallRefused $e) {
            return "the app is {$e->reason}";
        } catch (UntrustedAgentResponse $e) {
            return "its answer could not be trusted: {$e->reason}";
        } catch (ConnectionException) {
            return 'it could not be reached';
        } catch (RuntimeException $e) {
            return class_basename($e);
        }

        return $reply->successful() ? null : "it answered with status {$reply->status}";
    }

    private static function pairFailure(UntrustedAgentResponse $e): string
    {
        return match (true) {
            $e->status === 403 && $e->reason === UntrustedAgentResponse::Unsigned => 'The app refused the pairing code: it is wrong, expired or already used. Run php artisan ops:pair there for a new one.',
            $e->status === 401 => "The app refused this console's signature (check both clocks, and that no proxy rewrites the Host header).",
            $e->status === 404 => 'No agent answered at that URL (is the agent role on, and is the URL right?).',
            $e->status === 503 => 'The app is not ready (it may have no key yet: php artisan ops:keys there).',
            default => "The app's answer could not be trusted ({$e->reason}).",
        };
    }

    private static function replyMessage(AgentReply $reply): string
    {
        $message = $reply->body['message'] ?? null;

        return is_string($message) && $message !== ''
            ? mb_substr($message, 0, 255)
            : "The app refused the pairing (status {$reply->status}).";
    }

    private static function rowProblem(?OpsApp $row, string $key): ?string
    {
        return match (true) {
            $row === null => "There is no app {$key}.",
            $row->isSelf() => self::SelfNotWritable,
            default => null,
        };
    }

    private function consoleKeyId(): ?string
    {
        try {
            return $this->keys->current()?->keyId();
        } catch (RuntimeException) {
            return null;
        }
    }

    private function consoleKeyProblem(): ?string
    {
        try {
            $key = $this->keys->current();
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }

        return $key instanceof KeyPair ? null : 'This console has no signing key: run php artisan ops:keys.';
    }

    private static function awsProblem(NewApp $app): ?string
    {
        return match (true) {
            $app->awsCluster !== null && preg_match(self::AwsNamePattern, $app->awsCluster) !== 1 => 'The ECS cluster is letters, digits, - and _, at most 255 characters.',
            ! self::allMatch($app->awsServices, self::AwsNamePattern) => 'ECS services are letters, digits, - and _, at most 255 characters each and at most 20 of them.',
            ! self::allMatch($app->awsLogGroups, self::LogGroupPattern) => 'Log groups are letters, digits and _-/.#, at most 512 characters each and at most 20 of them.',
            ! self::allMatch($app->awsQueues, self::QueuePattern) => 'Queues are letters, digits and _:.-, at most 255 characters each and at most 20 of them.',
            $app->awsRoleArn !== null && preg_match(AwsApps::RoleArnPattern, $app->awsRoleArn) !== 1 => 'The role ARN must be an IAM role ARN (arn:aws:iam::<account>:role/<name>).',
            default => null,
        };
    }

    /**
     * @param  list<string>  $items
     */
    private static function allMatch(array $items, string $pattern): bool
    {
        if (count($items) > self::MaxAwsItems) {
            return false;
        }

        foreach ($items as $item) {
            if (preg_match($pattern, $item) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<string>
     */
    private static function scopeValues(mixed $scopes): array
    {
        return array_map(static fn (Scope $scope): string => $scope->value, Scope::listFrom($scopes));
    }

    private static function compact(#[\SensitiveParameter] string $code): string
    {
        return str_replace([' ', '-'], '', $code);
    }
}
