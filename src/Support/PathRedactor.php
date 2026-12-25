<?php

declare(strict_types=1);

namespace FancyHeuristics\Support;

use function array_fill_keys;
use function array_map;
use function explode;
use function implode;
use function is_array;
use function preg_match;
use function preg_replace;
use function preg_split;
use function strcspn;
use function strlen;
use function strtolower;
use function substr;

/**
 * Takes secrets out of a page address before it is stored.
 *
 * Sites put one-time secrets in the path itself: /reset-password/{token},
 * /invites/accept/{token}. A part of the path is replaced by `:token` when
 *
 *   1. it comes after a word that announces a secret (`reset-password`,
 *      `invite`, `verify`, ...). This catches short codes too; or
 *   2. it looks random: a UUID, a long run mixing letters and digits, or text
 *      that keeps switching between upper case, lower case and digits; or
 *   3. it holds an email address.
 *
 * Percent-encoding is undone before a part is judged, so it hides nothing.
 * Plain numbers and ordinary words stay, so /orders/123 and /blog/my-first-post
 * are unchanged. It would rather replace too much than too little: a report
 * that groups two pages is a smaller loss than a stored password link.
 *
 * Redacting twice gives the same result as redacting once. The collector and
 * the Python server follow the same rules; change them together.
 */
final class PathRedactor
{
    public const PLACEHOLDER = ':token';

    /**
     * Words after which every later part is treated as secret. Case, `-`, `_`
     * and a file extension do not matter: reset_password, ResetPassword and
     * reset-password.php all count as `reset-password`.
     *
     * @var list<string>
     */
    public const SECRET_WORDS = [
        'accept', 'accept-invitation', 'accept-invite', 'account-recovery', 'activate',
        'activation', 'change-password', 'claim', 'confirm', 'confirm-email',
        'confirmation', 'create-password', 'email-confirmation', 'email-verification',
        'forgot-password', 'invitation', 'invitations', 'invite', 'invites', 'join',
        'login-link', 'magic', 'magic-link', 'new-password', 'opt-out', 'otp', 'password',
        'password-reset', 'password-reset-confirm', 'passwordless', 'recover', 'recovery',
        'reset', 'reset-password', 'secret', 'secrets', 'set-password', 'share', 'shared',
        'sign-in-link', 'signed', 'token', 'tokens', 'unsubscribe', 'verification',
        'verify', 'verify-email',
    ];

    /**
     * Ordinary words that may follow a secret word and stay readable.
     *
     * @var list<string>
     */
    private const PLAIN_WORDS = [
        'create', 'done', 'edit', 'email', 'expired', 'new', 'sent', 'success',
    ];

    /** @var array<string, true> */
    private array $secret;

    /** @var array<string, true> */
    private array $plain;

    /** @param list<string>|null $secretWords null = SECRET_WORDS */
    public function __construct(?array $secretWords = null, private readonly bool $enabled = true)
    {
        $this->secret = array_fill_keys(array_map(self::word(...), $secretWords ?? self::SECRET_WORDS), true);
        $this->plain = array_fill_keys(self::PLAIN_WORDS, true);
    }

    public static function fromConfig(): self
    {
        $words = config('heuristics.paths.secret_words');

        return new self(
            is_array($words) ? array_values(array_map(strval(...), $words)) : null,
            (bool) config('heuristics.paths.redact', true),
        );
    }

    /** A pathname, without query string or fragment. */
    public function path(string $path): string
    {
        if (! $this->enabled) {
            return $path;
        }

        $afterSecretWord = false;
        $segments = explode('/', $path);

        foreach ($segments as $i => $segment) {
            if ($this->isSecret($segment, $afterSecretWord)) {
                $segments[$i] = self::PLACEHOLDER;
            }
        }

        return implode('/', $segments);
    }

    /**
     * A referrer: scheme, host and redacted path. The query string, fragment
     * and any user name are always removed.
     */
    public function url(string $url): string
    {
        if (! $this->enabled) {
            return $url;
        }

        $url = substr($url, 0, strcspn($url, '?#'));

        if (preg_match('~^((?:[a-z][a-z0-9+.-]*:)?//)(?:[^/]*@)?([^/]*)(.*)$~isD', $url, $m) === 1) {
            return $m[1].$m[2].$this->path($m[3]);
        }

        return $this->path($url);
    }

    /** Judge one part as it reads when decoded. An encoded slash makes several. */
    private function isSecret(string $segment, bool &$afterSecretWord): bool
    {
        $secret = false;

        foreach (explode('/', self::decode($segment)) as $part) {
            if ($part === '' || $this->isPlaceholder($part)) {
                continue;
            }

            $word = self::word($part);

            if (isset($this->secret[$word])) {
                $afterSecretWord = true;
            } elseif ($afterSecretWord ? ! isset($this->plain[$word]) : $this->looksSecret($part)) {
                $secret = true;
            }
        }

        return $secret;
    }

    /**
     * Undo percent-encoding, up to three layers deep. Only ASCII matters to the
     * rules, so an encoded byte above it becomes `-` and every runtime agrees.
     */
    private static function decode(string $segment): string
    {
        for ($i = 0; $i < 3; $i++) {
            $decoded = (string) preg_replace_callback(
                '/%([0-7][0-9A-Fa-f])/',
                static fn (array $m): string => chr((int) hexdec($m[1])),
                $segment,
            );

            if ($decoded === $segment) {
                break;
            }

            $segment = $decoded;
        }

        return (string) preg_replace('/%[89A-Fa-f][0-9A-Fa-f]/', '-', $segment);
    }

    private static function word(string $text): string
    {
        return str_replace(['-', '_'], '', (string) preg_replace('/[.][a-z]{2,5}$/D', '', strtolower($text)));
    }

    /** A route template's own part: `:id`, `{id}` or `[id]`. */
    private function isPlaceholder(string $segment): bool
    {
        return preg_match('/^(?::[A-Za-z_][A-Za-z0-9_]{0,31}|\{[A-Za-z_][A-Za-z0-9_:?]{0,31}\}|\[[.A-Za-z_][.A-Za-z0-9_]{0,31}\])$/D', $segment) === 1;
    }

    private function looksSecret(string $segment): bool
    {
        if (str_contains($segment, '@')) {
            return true;
        }

        if (preg_match('/[0-9A-Fa-f]{8}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{12}/', $segment) === 1) {
            return true;
        }

        $length = 0;
        $pairs = 0;
        $changes = 0;

        foreach (preg_split('/[^A-Za-z0-9]+/', $segment, flags: PREG_SPLIT_NO_EMPTY) ?: [] as $run) {
            $size = strlen($run);

            if ($size >= 16 && preg_match('/[0-9]/', $run) === 1 && preg_match('/[A-Za-z]/', $run) === 1) {
                return true;
            }

            $length += $size;
            $pairs += $size - 1;

            for ($i = 1; $i < $size; $i++) {
                $before = $this->kind($run[$i - 1]);
                $now = $this->kind($run[$i]);

                // A capital starting a word is ordinary writing, not a change.
                if ($now !== $before && ! ($before === 1 && $now === 2)) {
                    $changes++;
                }
            }
        }

        // Random text changes kind at about 45% of its characters, words and
        // CamelCase names at under 20%. The line is at 25%.
        return $length >= 12 && $changes * 4 >= $pairs;
    }

    private function kind(string $char): int
    {
        return match (true) {
            $char <= '9' => 0,
            $char <= 'Z' => 1,
            default => 2,
        };
    }
}
