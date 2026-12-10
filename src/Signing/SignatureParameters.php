<?php

declare(strict_types=1);

namespace LaravelAwsOps\Signing;

/**
 * The covered components and parameters of one RFC 9421 signature: the
 * value of its Signature-Input member, which is also its
 * "@signature-params" line.
 */
final readonly class SignatureParameters
{
    public const int MaxHeaderLength = 2048;

    private const string ItemPattern = '/^"[a-z0-9@_.-]+"(?:;req)?(?:;key="[a-z0-9_-]+")?\z/';

    private const string ParameterPattern = '/\G;([a-z]+)=(\d{1,12}|"[\x20\x21\x23-\x5B\x5D-\x7E]*")/';

    private const array StringParameters = ['keyid', 'nonce', 'alg', 'tag'];

    /**
     * @param  list<string>  $components  serialized identifiers, e.g. "@method" or "signature";req;key="ops"
     * @param  string|null  $raw  the member value exactly as received
     */
    public function __construct(
        public array $components,
        public int $created,
        public string $keyId,
        public ?string $nonce = null,
        public ?string $alg = null,
        public ?string $tag = null,
        public ?string $raw = null,
    ) {}

    public function serialize(): string
    {
        if ($this->raw !== null) {
            return $this->raw;
        }

        $value = '('.implode(' ', $this->components).');created='.$this->created;

        if ($this->nonce !== null) {
            $value .= ';nonce="'.$this->nonce.'"';
        }

        $value .= ';keyid="'.$this->keyId.'"';

        if ($this->alg !== null) {
            $value .= ';alg="'.$this->alg.'"';
        }

        if ($this->tag !== null) {
            $value .= ';tag="'.$this->tag.'"';
        }

        return $value;
    }

    /**
     * The label's member of a Signature-Input dictionary, under a strict
     * RFC 8941 subset; null on any deviation.
     */
    public static function parse(string $dictionaryHeader, string $label): ?self
    {
        $value = self::member($dictionaryHeader, $label);

        if ($value === null || ! str_starts_with($value, '(')) {
            return null;
        }

        $close = strpos($value, ')');

        if ($close === false) {
            return null;
        }

        $inner = substr($value, 1, $close - 1);

        if ($inner === '' || str_contains($inner, '(')) {
            return null;
        }

        $components = explode(' ', $inner);

        foreach ($components as $component) {
            if (preg_match(self::ItemPattern, $component) !== 1) {
                return null;
            }
        }

        if (count(array_unique($components)) !== count($components)) {
            return null;
        }

        $parameters = self::parameters(substr($value, $close + 1));

        if ($parameters === null
            || ! is_int($parameters['created'] ?? null)
            || ! is_string($parameters['keyid'] ?? null)) {
            return null;
        }

        return new self(
            components: $components,
            created: $parameters['created'],
            keyId: $parameters['keyid'],
            nonce: self::optionalString($parameters, 'nonce'),
            alg: self::optionalString($parameters, 'alg'),
            tag: self::optionalString($parameters, 'tag'),
            raw: $value,
        );
    }

    /**
     * The value of the label's member, verbatim; null when the header is
     * malformed, too long, or holds the label other than exactly once.
     */
    public static function member(string $dictionaryHeader, string $label): ?string
    {
        $members = self::members($dictionaryHeader);

        if ($members === null) {
            return null;
        }

        $found = null;

        foreach ($members as [$key, $value]) {
            if ($key !== $label) {
                continue;
            }

            if ($found !== null) {
                return null;
            }

            $found = $value;
        }

        return $found;
    }

    /**
     * Splits a dictionary into [key, value] members at top-level commas,
     * respecting quotes and parentheses. Null when malformed.
     *
     * @return list<array{0: string, 1: string}>|null
     */
    public static function members(string $dictionaryHeader): ?array
    {
        if (strlen($dictionaryHeader) > self::MaxHeaderLength) {
            return null;
        }

        $parts = [];
        $current = '';
        $quoted = false;
        $depth = 0;

        for ($i = 0, $length = strlen($dictionaryHeader); $i < $length; $i++) {
            $char = $dictionaryHeader[$i];

            if ($quoted) {
                if ($char === '\\') {
                    return null;
                }

                if ($char === '"') {
                    $quoted = false;
                }

                $current .= $char;

                continue;
            }

            if ($char === '"') {
                $quoted = true;
            } elseif ($char === '(') {
                $depth++;
            } elseif ($char === ')') {
                if (--$depth < 0) {
                    return null;
                }
            } elseif ($char === ',' && $depth === 0) {
                $parts[] = $current;
                $current = '';

                continue;
            }

            $current .= $char;
        }

        if ($quoted || $depth !== 0) {
            return null;
        }

        $parts[] = $current;
        $members = [];

        foreach ($parts as $part) {
            $part = trim($part, ' ');

            if (preg_match('/^([a-z*][a-z0-9_.*-]*)=(.+)\z/s', $part, $match) !== 1) {
                return null;
            }

            $members[] = [$match[1], $match[2]];
        }

        return $members;
    }

    /**
     * @return array<string, int|string>|null
     */
    private static function parameters(string $text): ?array
    {
        $parameters = [];
        $offset = 0;

        while ($offset < strlen($text)) {
            if (preg_match(self::ParameterPattern, $text, $match, 0, $offset) !== 1) {
                return null;
            }

            $offset += strlen($match[0]);
            [, $name, $value] = $match;

            if (array_key_exists($name, $parameters)) {
                return null;
            }

            $isString = str_starts_with($value, '"');

            if ($name === 'created' && ! $isString) {
                $parameters[$name] = (int) $value;
            } elseif (in_array($name, self::StringParameters, true) && $isString) {
                $parameters[$name] = substr($value, 1, -1);
            } else {
                return null;
            }
        }

        return $parameters;
    }

    /**
     * @param  array<string, int|string>  $parameters
     */
    private static function optionalString(array $parameters, string $name): ?string
    {
        $value = $parameters[$name] ?? null;

        return is_string($value) ? $value : null;
    }
}
