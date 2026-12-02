<?php

namespace App\Support;

use App\Services\PlatformSettings;
use Illuminate\Validation\ValidationException;

/**
 * Optional allow/block lists for public self-serve registration email domains.
 *
 * Blank defaults mean no restriction. When allowed is non-empty, the domain
 * must match it; blocked domains are always rejected.
 */
final class SignupEmailDomainPolicy
{
    public const BLOCKED_MESSAGE = 'Registrations from this email domain are not allowed.';

    public const NOT_ALLOWED_MESSAGE = 'Registrations from this email domain are not allowed.';

    public function __construct(private readonly PlatformSettings $settings) {}

    /**
     * @return array{allowed: bool, message: string|null}
     */
    public function evaluate(string $email): array
    {
        $domain = $this->domainFromEmail($email);

        if ($domain === null) {
            return ['allowed' => true, 'message' => null];
        }

        $blocked = $this->parseDomainList((string) $this->settings->get('security.blocked_signup_email_domains'));
        if ($blocked !== [] && in_array($domain, $blocked, true)) {
            return ['allowed' => false, 'message' => self::BLOCKED_MESSAGE];
        }

        $allowed = $this->parseDomainList((string) $this->settings->get('security.allowed_signup_email_domains'));
        if ($allowed !== [] && ! in_array($domain, $allowed, true)) {
            return ['allowed' => false, 'message' => self::NOT_ALLOWED_MESSAGE];
        }

        return ['allowed' => true, 'message' => null];
    }

    public function assertAllowed(string $email): void
    {
        $result = $this->evaluate($email);

        if (! $result['allowed']) {
            throw ValidationException::withMessages([
                'email' => $result['message'] ?? self::BLOCKED_MESSAGE,
            ]);
        }
    }

    private function domainFromEmail(string $email): ?string
    {
        $normalized = mb_strtolower(trim($email));
        $at = strrpos($normalized, '@');

        if ($at === false || $at === strlen($normalized) - 1) {
            return null;
        }

        return substr($normalized, $at + 1);
    }

    /**
     * @return list<string>
     */
    private function parseDomainList(string $raw): array
    {
        if (trim($raw) === '') {
            return [];
        }

        $parts = preg_split('/[\s,;]+/', mb_strtolower($raw)) ?: [];
        $domains = [];

        foreach ($parts as $part) {
            $domain = trim($part, " \t\n\r\0\x0B.");

            if ($domain === '' || ! str_contains($domain, '.')) {
                continue;
            }

            $domains[] = $domain;
        }

        return array_values(array_unique($domains));
    }
}
