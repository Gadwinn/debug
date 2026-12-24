<?php

declare(strict_types=1);

namespace G\Debug;

use Throwable;

/**
 * Hides the sensitive values shown by the collectors, recognised by the name of their field.
 *
 * A name is sensitive when it contains one of the FRAGMENTS ("userPassword"), when one of its
 * words is one of the WORDS ("X-Auth", "db_pwd", but not "author"), or when it is one of the
 * NAMES. Case is ignored. In a text, the same goes for the parameters of the URLs it contains.
 */
final class Mask
{
    public const string MASK = '***';

    public const array FRAGMENTS = [
        'password', 'passwd', 'passphrase', 'secret', 'token', 'key', 'authorization', 'credential',
        'cookie', 'session', 'sessid', 'signature', 'jwt',
    ];

    public const array WORDS = ['pass', 'pwd', 'mdp', 'auth', 'otp', 'pin', 'sid', 'sig'];

    public const array NAMES = ['code'];

    /** Characters rawurlencode() encodes although a path may contain them */
    private const array PATH_CHARACTERS = [
        '%21' => '!', '%24' => '$', '%26' => '&', '%27' => "'", '%28' => '(', '%29' => ')', '%2A' => '*',
        '%2B' => '+', '%2C' => ',', '%2F' => '/', '%3A' => ':', '%3B' => ';', '%3D' => '=', '%40' => '@',
    ];

    /** Limits of the words of a name: separators, digits and camelCase */
    private const string WORD_LIMIT = '/[^a-zA-Z]+|(?<=[a-z])(?=[A-Z])/';

    /** Shorter values are not looked for in the texts: they would match anywhere */
    private const int MIN_VALUE_LENGTH = 4;

    /** Arrays may contain themselves, by reference */
    private const int MAX_DEPTH = 10;
    private const string TOO_DEEP = '…';

    /** URLs given as parameters of other URLs */
    private const int MAX_NESTED_URLS = 5;

    /**
     * @var list<string>
     */
    private readonly array $fragments;

    /**
     * @param list<string> $extraFragments Name fragments to mask in addition to FRAGMENTS.
     */
    public function __construct(array $extraFragments = [])
    {
        $this->fragments = array_values(array_filter(
            array_map(strtolower(...), [...self::FRAGMENTS, ...$extraFragments]),
            static fn (string $fragment): bool => $fragment !== '',
        ));
    }

    public function isSensitive(string $name): bool
    {
        $lower = strtolower($name);

        foreach ($this->fragments as $fragment) {
            if (str_contains($lower, $fragment)) {
                return true;
            }
        }

        $words = array_map(strtolower(...), preg_split(self::WORD_LIMIT, $name) ?: []);

        return in_array($lower, self::NAMES, true) || array_intersect($words, self::WORDS) !== [];
    }

    /**
     * Copy of an array whose sensitive keys and URLs are masked, recursively. An exception is
     * replaced with its class, its origin and its masked message.
     *
     * @param array<array-key, mixed> $values
     *
     * @return array<array-key, mixed>
     */
    public function values(array $values): array
    {
        return $this->copy($values, 0);
    }

    /**
     * @param array<array-key, mixed> $values
     *
     * @return array<array-key, mixed>
     */
    private function copy(array $values, int $depth): array
    {
        // A new array: writing in the given one would change the variables it holds by reference
        $masked = [];
        foreach ($values as $key => $value) {
            $masked[$key] = match (true) {
                is_string($key) && $this->isSensitive($key) => self::MASK,
                is_array($value) => $depth < self::MAX_DEPTH ? $this->copy($value, $depth + 1) : self::TOO_DEEP,
                is_string($value) => $this->text($value),
                $value instanceof Throwable => $this->text(Html::stringify($value)),
                default => $value,
            };
        }

        return $masked;
    }

    /**
     * Mask the credentials and the sensitive parameters of the URLs contained in a text, and
     * the given values wherever they appear.
     *
     * @param list<string> $values
     */
    public function text(string $text, array $values = []): string
    {
        foreach ($values as $value) {
            if (strlen($value) >= self::MIN_VALUE_LENGTH) {
                $encoded = rawurlencode($value);
                // What an URI leaves as is in a path
                $path = strtr($encoded, self::PATH_CHARACTERS);
                $text = str_replace([$value, $encoded, $path], self::MASK, $text);
            }
        }

        // Up to the last "@": a password may contain one
        $text = preg_replace('~(?<=://)[^/?#\s]+@~', self::MASK . '@', $text) ?? self::MASK;

        return $this->parameters($text, 0);
    }

    /**
     * Mask the sensitive parameters of the URLs of a text, and those of the URLs they contain
     * ("?next=/reset?token=..."), encoded or not.
     */
    private function parameters(string $text, int $level): string
    {
        return preg_replace_callback(
            '/([?&#;])([^=&#;?\s]+)=([^&#;\s]+)/',
            function (array $match) use ($level): string {
                [, $separator, $name, $value] = $match;
                $masked = match (true) {
                    $this->isSensitive(urldecode($name)) => self::MASK,
                    !str_contains($value, '=') && stripos($value, '%') === false => $value,
                    $level >= self::MAX_NESTED_URLS => self::MASK,
                    default => $this->nested($value, $level + 1),
                };

                return "$separator$name=$masked";
            },
            $text,
        ) ?? self::MASK;
    }

    private function nested(string $value, int $level): string
    {
        $masked = $this->parameters($value, $level);
        $decoded = rawurldecode($masked);
        if ($decoded === $masked) {
            return $masked;
        }

        $safe = preg_replace('~(?<=://)[^/?#\s]+@~', self::MASK . '@', $decoded) ?? self::MASK;
        $safe = $this->parameters($safe, $level);

        return $safe === $decoded ? $masked : $safe;
    }

    /**
     * The sensitive values of an array, to give to text().
     *
     * @param array<array-key, mixed> $values
     *
     * @return list<string>
     */
    public function sensitiveValues(array $values): array
    {
        $found = [];
        foreach ($values as $key => $value) {
            if (is_string($key) && is_string($value) && $this->isSensitive($key)) {
                $found[] = $value;
            }
        }

        return $found;
    }
}
