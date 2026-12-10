<?php

declare(strict_types=1);

namespace LaravelAwsOps\Audit;

/**
 * What an audit row records. Reads of logs, database and cache are
 * audited as well as every MFA and step-up attempt.
 */
enum AuditAction: string
{
    case MfaVerified = 'mfa.verified';
    case MfaFailed = 'mfa.failed';
    case StepUpConfirmed = 'step_up.confirmed';
    case StepUpFailed = 'step_up.failed';
    case ViewLogs = 'view.logs';
    case QueryLogs = 'logs.query';
    case ViewLiveLogs = 'view.live_logs';
    case TailLogs = 'logs.tail';
    case ViewDatabase = 'view.database';
    case ViewCache = 'view.cache';
    case ViewRunningItems = 'view.running_items';
    case ViewQueues = 'view.queues';
    case ViewFleet = 'view.fleet';
    case HorizonAction = 'horizon.action';
    case IssueStatusChanged = 'apm.issue_status';
    case ArtisanRun = 'artisan.run';
    case ArtisanCancel = 'artisan.cancel';
    case EcsStopTask = 'ecs.stop_task';
    case EcsRestartService = 'ecs.restart_service';
    case EcsSetDesiredCount = 'ecs.desired_count';
    case AutoscalingSetCapacity = 'autoscaling.capacity';
    case AutoscalingSetPolicyTarget = 'autoscaling.policy_target';
    case InfraModeSwitch = 'infra.mode_switch';
    case SettingsChange = 'settings.change';
    case ViewSecrets = 'view.secrets';
    case SecretSet = 'infra.secret_set';
    case SecretDelete = 'infra.secret_delete';
    case AgentRefused = 'agent.refused';
    case AgentQueueRetry = 'agent.queue_retry';
    case AgentQueueForget = 'agent.queue_forget';
    case AgentCacheForget = 'agent.cache_forget';
    case AgentArtisanRun = 'agent.artisan';
    case AgentApmIssueStatus = 'agent.apm_issue_status';
    case AgentPaired = 'agent.paired';
    case AgentPairRefused = 'agent.pair_refused';
    case AgentUnpaired = 'agent.unpaired';
    case AgentConsoleKeyRotated = 'agent.console_key_rotated';
    case AgentConsoleKeyRetired = 'agent.console_key_retired';
    case FleetAppAdded = 'fleet.app_added';
    case FleetAppScopesChanged = 'fleet.app_scopes';
    case FleetAppRemoved = 'fleet.app_removed';
    case FleetConsoleKeyRotated = 'fleet.console_key_rotated';
    case FleetAppUntrusted = 'fleet.app_untrusted';
    case AppQueueRetry = 'app.queue_retry';
    case AppQueueForget = 'app.queue_forget';
    case AppCacheForget = 'app.cache_forget';

    public function label(): string
    {
        return match ($this) {
            self::MfaVerified => 'MFA verified',
            self::MfaFailed => 'MFA failed',
            self::StepUpConfirmed => 'Step-up confirmed',
            self::StepUpFailed => 'Step-up failed',
            self::ViewLogs => 'Viewed logs',
            self::QueryLogs => 'Logs query',
            self::ViewLiveLogs => 'Viewed live logs',
            self::TailLogs => 'Live logs filter',
            self::ViewDatabase => 'Viewed database',
            self::ViewCache => 'Viewed cache',
            self::ViewRunningItems => 'Viewed running items',
            self::ViewQueues => 'Viewed queues',
            self::ViewFleet => 'Viewed fleet',
            self::HorizonAction => 'Horizon action',
            self::IssueStatusChanged => 'Issue status changed',
            self::ArtisanRun => 'Artisan command',
            self::ArtisanCancel => 'Artisan command cancelled',
            self::EcsStopTask => 'ECS task stopped',
            self::EcsRestartService => 'ECS service restarted',
            self::EcsSetDesiredCount => 'ECS desired count set',
            self::AutoscalingSetCapacity => 'Autoscaling min/max set',
            self::AutoscalingSetPolicyTarget => 'Autoscaling policy target set',
            self::InfraModeSwitch => 'Infra mode switch',
            self::SettingsChange => 'Settings changed',
            self::ViewSecrets => 'Viewed secrets',
            self::SecretSet => 'Secret key set',
            self::SecretDelete => 'Secret key deleted',
            self::AgentRefused => 'Agent call refused',
            self::AgentQueueRetry => 'Agent: failed job retried',
            self::AgentQueueForget => 'Agent: failed job forgotten',
            self::AgentCacheForget => 'Agent: cache key forgotten',
            self::AgentArtisanRun => 'Agent: artisan command',
            self::AgentApmIssueStatus => 'Agent: issue status changed',
            self::AgentPaired => 'Agent: console paired',
            self::AgentPairRefused => 'Agent: pairing refused',
            self::AgentUnpaired => 'Agent: console unpaired',
            self::AgentConsoleKeyRotated => 'Agent: new console key trusted',
            self::AgentConsoleKeyRetired => 'Agent: old console key dropped',
            self::FleetAppAdded => 'App added (paired)',
            self::FleetAppScopesChanged => 'App scopes changed',
            self::FleetAppRemoved => 'App removed',
            self::FleetConsoleKeyRotated => 'Console key rotated',
            self::FleetAppUntrusted => 'App marked untrusted',
            self::AppQueueRetry => 'Failed job retried',
            self::AppQueueForget => 'Failed job forgotten',
            self::AppCacheForget => 'Cache key forgotten',
        };
    }
}
