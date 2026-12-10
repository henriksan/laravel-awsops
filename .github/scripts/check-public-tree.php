<?php

declare(strict_types=1);

/*
 * Checks the public tree for what must never be published: internal
 * identifiers, AWS account ids, access keys, private keys, GitHub tokens,
 * private e-mail addresses, home-directory paths and foreign licence notices.
 *
 *   php .github/scripts/check-public-tree.php [--root=DIR] [--identifiers=FILE]
 *
 * The private development repository keeps a list of known internal
 * identifiers (one regex per line) in release/internal-identifiers.txt, which
 * is never exported; the public repository runs the generic rules only.
 *
 * Exit codes: 0 clean, 1 findings, 2 usage or configuration error. Matched
 * text is never printed whole.
 */

namespace LaravelAwsOps\Tools;

use InvalidArgumentException;

require_once __DIR__.'/PublicTree.php';

final class PublicTreeCheck
{
    /**
     * AWS's canonical example and a second all-ones fake; fixtures needing
     * more accounts must build ids at runtime, never add exceptions.
     */
    public const array DocumentedFakeAccounts = ['123456789012', '111111111111'];

    public const string IdentifiersPath = 'release/internal-identifiers.txt';

    /** Domains reserved for documentation and testing (RFC 2606, RFC 6761, RFC 6762). */
    private const array ReservedSuffixes = ['.test', '.example', '.invalid', '.localhost', '.internal', '.local'];

    private const array ReservedDomains = ['example.com', 'example.org', 'example.net'];

    private const array NoReplyDomains = ['users.noreply.github.com'];

    /** Third-party metadata: authors' addresses are not ours to police. */
    private const array EmailSkippedFiles = ['composer.lock', 'package-lock.json'];

    /**
     * Generic rules, safe to publish. Each pattern is written so that it
     * cannot match its own source text.
     *
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'aws-account-id' => ['~\b\d{12}\b~'],
            'aws-access-key' => ['~\b(?:AKIA|ASIA)[A-Z2-7]{16}\b~'],
            'private-key' => ['~-{5}BEGIN[ ](?:[A-Z0-9]+[ ])*PRIVATE[ ]KEY-{5}~'],
            'github-token' => ['~\bgh[pousr]_[A-Za-z0-9]{36,}\b~', '~\bgithub_pat_[A-Za-z0-9_]{22,}~'],
            'email' => ['~[A-Za-z0-9._%+-]+@((?:[A-Za-z0-9-]+\.)+[A-Za-z]{2,})\b~'],
            'home-path' => ['~(?<![\w.])/(?:home|Users)/[a-z][a-z0-9._-]*/~'],
            'foreign-licence' => [
                '~All[ ]rights[ ]reserved~i',
                '~\bpropriet[a]ry\b~i',
                '~SPDX-License-Identifier[:][ \t]*(?!MIT\b)\S+~i',
                '~GNU[ ](?:Affero[ ]|Lesser[ ])?General[ ]Public[ ]License~i',
            ],
        ];
    }

    /**
     * Compiles the identifier list: one regex per non-comment line.
     *
     * @return list<string>
     */
    public static function identifiers(string $file): array
    {
        $lines = @file($file, FILE_IGNORE_NEW_LINES);

        if ($lines === false) {
            throw new InvalidArgumentException("cannot read the identifier list {$file}");
        }

        $patterns = [];

        foreach ($lines as $number => $line) {
            $entry = trim($line);

            if ($entry === '' || str_starts_with($entry, '#')) {
                continue;
            }

            $pattern = '~(?:'.str_replace('~', '\~', $entry).')~iu';

            if (@preg_match($pattern, '') === false) {
                throw new InvalidArgumentException('identifiers line '.($number + 1).': '.preg_last_error_msg());
            }

            $patterns[] = $pattern;
        }

        return $patterns;
    }

    /**
     * @param  list<string>  $identifiers  compiled identifier patterns
     * @return list<string> one line per finding, "path:line: rule"
     */
    public static function scan(string $root, array $identifiers, ?string $identifierFile): array
    {
        $root = rtrim($root, '/');
        $skip = $identifierFile !== null ? realpath($identifierFile) : false;
        $findings = [];

        foreach (PublicTree::files($root) as $path) {
            $absolute = $root.'/'.$path;

            if (($skip !== false && realpath($absolute) === $skip) || ! PublicTree::isText($absolute)) {
                continue;
            }

            $lines = preg_split('~\R~', (string) file_get_contents($absolute)) ?: [];

            foreach ($lines as $index => $line) {
                $at = $path.':'.($index + 1).': ';

                foreach (self::rules() as $rule => $patterns) {
                    foreach ($patterns as $pattern) {
                        if (preg_match_all($pattern, $line, $matches, PREG_SET_ORDER) < 1) {
                            continue;
                        }

                        foreach ($matches as $match) {
                            if (! self::excepted($rule, $match, $path)) {
                                $findings[] = $at.$rule.' ('.mb_substr($match[0], 0, 4).'…)';
                            }
                        }
                    }
                }

                foreach ($identifiers as $entry => $pattern) {
                    if (preg_match($pattern, $line) === 1) {
                        $findings[] = $at.'internal identifier (list entry '.($entry + 1).')';
                    }
                }
            }
        }

        return $findings;
    }

    /**
     * @param  array<int|string, string>  $match
     */
    private static function excepted(string $rule, array $match, string $path): bool
    {
        return match ($rule) {
            'aws-account-id' => in_array($match[0], self::DocumentedFakeAccounts, true),
            'aws-access-key' => str_ends_with($match[0], 'EXAMPLE'),
            'email' => in_array(basename($path), self::EmailSkippedFiles, true) || self::reservedDomain($match[1]),
            'foreign-licence' => $path === 'LICENSE',
            default => false,
        };
    }

    private static function reservedDomain(string $domain): bool
    {
        $domain = strtolower($domain);

        foreach (self::ReservedSuffixes as $suffix) {
            if (str_ends_with($domain, $suffix)) {
                return true;
            }
        }

        foreach ([...self::ReservedDomains, ...self::NoReplyDomains] as $reserved) {
            if ($domain === $reserved || str_ends_with($domain, '.'.$reserved)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $argv
     */
    public static function main(array $argv): int
    {
        $root = getcwd() ?: '.';
        $identifierFile = null;

        foreach (array_slice($argv, 1) as $argument) {
            if (str_starts_with($argument, '--root=')) {
                $root = substr($argument, 7);
            } elseif (str_starts_with($argument, '--identifiers=')) {
                $identifierFile = substr($argument, 14);
            } else {
                fwrite(STDERR, "unknown option {$argument}\nusage: php check-public-tree.php [--root=DIR] [--identifiers=FILE]\n");

                return 2;
            }
        }

        if (! is_dir($root)) {
            fwrite(STDERR, "no such root directory: {$root}\n");

            return 2;
        }

        $root = (string) realpath($root);
        $identifierFile ??= is_file($root.'/'.self::IdentifiersPath) ? $root.'/'.self::IdentifiersPath : null;

        try {
            $identifiers = $identifierFile !== null ? self::identifiers($identifierFile) : [];
            $findings = self::scan($root, $identifiers, $identifierFile);
            $count = count(PublicTree::files($root));
        } catch (InvalidArgumentException $exception) {
            fwrite(STDERR, $exception->getMessage()."\n");

            return 2;
        }

        foreach ($findings as $finding) {
            echo $finding, PHP_EOL;
        }

        echo $count, ' files, ', count($identifiers), ' known identifiers, ', count($findings), ' findings', PHP_EOL;

        return $findings === [] ? 0 : 1;
    }
}

exit(PublicTreeCheck::main($argv));
