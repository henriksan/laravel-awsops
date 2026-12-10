<?php

declare(strict_types=1);

use LaravelAwsOps\Logs\LogQuery;
use LaravelAwsOps\Logs\QueryTemplate;

it('builds a fixed pipeline per template', function (): void {
    expect(LogQuery::build(QueryTemplate::Errors, 'wallet', 'a3f9c1d2e4b5a6978877665544332211', 50))->toBe(implode("\n| ", [
        'fields @timestamp, @logStream, @message',
        QueryTemplate::Errors->filterStage(),
        'filter @logStream like "/a3f9c1d2e4b5a6978877665544332211"',
        'filter @message like "wallet"',
        'sort @timestamp desc',
        'limit 50',
    ]))->and(LogQuery::build(QueryTemplate::Recent))->toBe("fields @timestamp, @logStream, @message\n| sort @timestamp desc\n| limit 1000");
});

it('keeps a hostile text filter inside its string literal', function (string $text): void {
    foreach (QueryTemplate::cases() as $template) {
        $harmless = LogQuery::build($template, 'x');
        $query = LogQuery::build($template, $text);

        $stages = explode("\n| ", $query);

        // Same stages, in the same order; only the text literal differs.
        expect($stages)->toHaveCount(count(explode("\n| ", $harmless)))
            ->and(str_replace(LogQuery::literal(LogQuery::cleanText($text)), LogQuery::literal('x'), $query))->toBe($harmless);

        $textStage = collect($stages)->first(fn (string $stage): bool => str_starts_with($stage, 'filter @message like "'));
        $literal = substr($textStage, strlen('filter @message like '));
        [$value, $used] = readInsightsLiteral($literal);

        // The literal ends exactly where the stage ends and decodes back to the text.
        expect($used)->toBe(strlen($literal))
            ->and($value)->toBe(LogQuery::cleanText($text));
    }
})->with([
    'pipe' => 'x | stats count(*) by @logStream',
    'quote' => 'x" | fields @message | filter "1',
    'quote and pipe' => '"|"|"',
    'backslash before quote' => 'x\\" | display @message | filter "',
    'trailing backslash' => 'abc\\',
    'newline stage' => "x\n| stats count(*)",
    'carriage return and tab' => "x\r\n\t| limit 1",
    'regex' => '/.*/ | parse @message "*" as secret',
    'comment' => 'x # comment',
]);

it('turns control characters into spaces and caps the length', function (): void {
    expect(LogQuery::cleanText("a\nb\tc\x00d"))->toBe('a b c d')
        ->and(mb_strlen(LogQuery::cleanText(str_repeat('x', 500))))->toBe(LogQuery::MaxTextLength)
        ->and(LogQuery::build(QueryTemplate::Recent, "\n"))->toBe(LogQuery::build(QueryTemplate::Recent));
});

it('accepts only an ECS task id as a task filter', function (string $taskId): void {
    expect(fn () => LogQuery::build(QueryTemplate::Recent, null, $taskId))->toThrow(InvalidArgumentException::class);
})->with(['abc', 'a3f9c1d2e4b5a6978877665544332211" | stats count(*)', 'A3F9C1D2E4B5A6978877665544332211']);

it('caps the row limit at 1,000', function (int $asked, int $limit): void {
    expect(LogQuery::clampLimit($asked))->toBe($limit)
        ->and(LogQuery::build(QueryTemplate::Recent, limit: $asked))->toEndWith("| limit {$limit}");
})->with([[5000, 1000], [1000, 1000], [10, 10], [0, 1], [-3, 1]]);
