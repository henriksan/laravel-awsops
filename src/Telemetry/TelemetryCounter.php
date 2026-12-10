<?php

declare(strict_types=1);

namespace LaravelAwsOps\Telemetry;

enum TelemetryCounter: string
{
    case WrittenBatches = 'written_batches';
    case WrittenRecords = 'written_records';
    case DroppedBackpressure = 'dropped_backpressure';
    case DroppedRecords = 'dropped_records';
    case SampledOut = 'sampled_out';
    case SelfExcluded = 'self_excluded';
    case IngestErrors = 'ingest_errors';
    case Failed = 'failed';
    case Ambiguous = 'ambiguous';
    case DuplicatesSkipped = 'duplicates_skipped';
}
