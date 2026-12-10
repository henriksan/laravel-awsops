<?php

declare(strict_types=1);

namespace LaravelAwsOps\Logs;

/**
 * Masks credentials in log lines before the console shows them: request
 * headers that carry credentials (including an app's own pass-key and token
 * headers), the secret fields apps put in log context (token,
 * player_token, password, pass_key, api_key…), bearer tokens, JWTs, AWS
 * access key ids, GitHub tokens and card numbers. It errs on the side of
 * masking too much. A host may add header and field names through the
 * constructor (names matching NamePattern only); with none it masks
 * exactly the built-in set.
 */
final class LogRedactor
{
    public const string Mask = '[redacted]';

    /** What an extra header or field name may look like. */
    public const string NamePattern = '/\A[A-Za-z0-9_.-]{1,64}\z/';

    /** @var list<string> */
    public const array Headers = [
        'Authorization',
        'Cookie',
        'Set-Cookie',
        'Proxy-Authorization',
        'X-XSRF-TOKEN',
        'X-CSRF-TOKEN',
        'Pass-Key',
        'Game-Launch-Pass-Key',
        'Game-Result-Pass-Key',
        'Session-Token',
        'X-Api-Key',
        'X-Signature',
    ];

    /** @var list<string> context keys, JSON keys and query parameters */
    public const array Fields = [
        'password',
        'password_confirmation',
        'current_password',
        'token',
        'player_token',
        'wallet_token',
        'session_token',
        'game_token',
        'launch_token',
        'access_token',
        'refresh_token',
        'id_token',
        'remember_token',
        'api_key',
        'apikey',
        'api_secret',
        'secret',
        'client_secret',
        'pass_key',
        'passkey',
        'signature',
        'private_key',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'github_token',
        'secretstring',
        'secret_string',
        'secret_value',
        'authorization',
        'cookie',
    ];

    /** @var list<array{0: string, 1: string|callable(array<int, string>): string}>|null */
    private ?array $rules = null;

    /** @var list<string> */
    private array $extraHeaders;

    /** @var list<string> */
    private array $extraFields;

    /**
     * @param  array<mixed>  $extraHeaders  header names to mask besides Headers
     * @param  array<mixed>  $extraFields  field names to mask besides Fields
     */
    public function __construct(array $extraHeaders = [], array $extraFields = [])
    {
        $this->extraHeaders = self::extraNames($extraHeaders, self::Headers);
        $this->extraFields = self::extraNames($extraFields, self::Fields);
    }

    public function redact(string $line): string
    {
        foreach ($this->rules() as [$pattern, $replacement]) {
            $line = is_string($replacement)
                ? (preg_replace($pattern, $replacement, $line) ?? self::Mask)
                : (preg_replace_callback($pattern, $replacement, $line) ?? self::Mask);
        }

        return $line;
    }

    /**
     * @return list<array{0: string, 1: string|callable(array<int, string>): string}>
     */
    private function rules(): array
    {
        if ($this->rules !== null) {
            return $this->rules;
        }

        $headers = [...self::Headers, ...$this->extraHeaders];
        $fields = [...self::Fields, ...$this->extraFields];
        $names = array_unique([
            ...array_map(fn (string $header): string => preg_quote($header, '/'), $headers),
            ...array_map(fn (string $header): string => preg_quote(str_replace('-', '_', $header), '/'), $headers),
            ...array_map(fn (string $field): string => preg_quote($field, '/'), $fields),
        ]);
        usort($names, fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $key = '(?:'.implode('|', $names).')';
        $mask = self::Mask;

        return $this->rules = [
            // JSON, escaped inside a JSON string: \"token\":\"abc\" or \"authorization\":[\"Bearer x\"]
            ['/(\\\\"'.$key.'\\\\"\s*:\s*\[?\s*)\\\\"(?:(?!\\\\").)*\\\\"/i', '$1\\"'.$mask.'\\"'],
            // JSON: "token":"abc", "authorization":["Bearer x"], "pass_key": 123
            ['/("'.$key.'"\s*:\s*\[?\s*)(?:"(?:[^"\\\\]|\\\\.)*"|[^\s,\]}"]+)/i', '$1"'.$mask.'"'],
            // PHP arrays: 'token' => 'abc', [token] => abc
            ["/('".$key."'\s*=>\s*)(?:'(?:[^'\\\\]|\\\\.)*'|[^\s,\]]+)/i", "\$1'".$mask."'"],
            ['/(\['.$key.'\]\s*=>\s*)\S+/i', '$1'.$mask],
            // Query strings and forms: token=abc&…, password=…
            ['/(?<![\w-])('.$key.')=[^&\s"\',;]+/i', '$1='.$mask],
            // Header lines: "Authorization: Bearer abc", "pass-key: abc" (to the end of the line)
            ['/(?<![\w"\'-])((?:'.implode('|', array_map(fn (string $header): string => preg_quote($header, '/'), $headers)).')\s*:\s*)[^\r\n]+/i', '$1'.$mask],
            // A Livewire call of the Secrets page: {"method":"saveValue","params":["the value"]}.
            ['/("method"\s*:\s*"saveValue"\s*,\s*"params"\s*:\s*\[\s*)"(?:[^"\\\\]|\\\\.)*"/', '$1"'.$mask.'"'],
            // Anything else that looks like a credential.
            ['/\bBearer\s+[A-Za-z0-9\-._~+\/]+=*/i', 'Bearer '.$mask],
            ['/\beyJ[A-Za-z0-9_-]{5,}\.[A-Za-z0-9_-]{5,}\.[A-Za-z0-9_-]*/', $mask],
            ['/\b(?:AKIA|ASIA)[A-Z0-9]{16}\b/', $mask],
            // GitHub tokens: fine-grained (github_pat_…) and classic/OAuth/app (ghp_, gho_, ghu_, ghs_, ghr_).
            ['/\b(?:github_pat_[A-Za-z0-9_]{20,}|gh[pousr]_[A-Za-z0-9]{20,})/', $mask],
            ['/(?<!\d)[2-6](?:[ -]?\d){12,18}(?!\d)/', function (array $match): string {
                return self::passesLuhn($match[0]) ? '[card]' : $match[0];
            }],
        ];
    }

    /**
     * @param  array<mixed>  $names
     * @param  list<string>  $builtIn
     * @return list<string>
     */
    private static function extraNames(array $names, array $builtIn): array
    {
        $known = array_map(strtolower(...), $builtIn);
        $extra = [];

        foreach ($names as $name) {
            if (! is_string($name)) {
                continue;
            }

            $name = trim($name);

            if (preg_match(self::NamePattern, $name) !== 1 || in_array(strtolower($name), $known, true)) {
                continue;
            }

            $known[] = strtolower($name);
            $extra[] = $name;
        }

        return $extra;
    }

    private static function passesLuhn(string $number): bool
    {
        $digits = preg_replace('/\D/', '', $number) ?? '';

        if (strlen($digits) < 13 || strlen($digits) > 19) {
            return false;
        }

        $sum = 0;

        foreach (str_split(strrev($digits)) as $index => $digit) {
            $value = (int) $digit;

            if ($index % 2 === 1) {
                $value *= 2;
                $value = $value > 9 ? $value - 9 : $value;
            }

            $sum += $value;
        }

        return $sum % 10 === 0;
    }
}
