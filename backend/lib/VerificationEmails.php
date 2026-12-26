<?php

/**
 * Works out which mailbox receives the ZeroSSL verification email of each domain.
 *
 * A certificate can span unrelated domains (e.g. autodiscover.first.ch and
 * autodiscover.second.ch). Each one must be confirmed from a mailbox on its own
 * domain, by default webmaster@<primary domain>.
 */
class VerificationEmails
{
    private const DEFAULT_MAILBOX = 'webmaster';

    /** Second-level labels that belong to the suffix, as in example.co.uk. */
    private const SECOND_LEVEL_SUFFIXES = ['ac', 'co', 'com', 'edu', 'gov', 'net', 'org'];

    /**
     * @param list<string>         $domains    Certificate domains, in request order.
     * @param array<string, mixed> $service    Service record.
     * @param array<string, mixed> $validation "validation" section of the ZeroSSL response.
     * @return list<string> One address per domain, in the same order.
     */
    public static function resolve(array $domains, array $service, array $validation = []): array
    {
        $custom = $service['verification_emails'] ?? [];
        $legacy = trim($service['verification_email'] ?? '');

        $emails = [];
        foreach ($domains as $domain) {
            $email = trim($custom[$domain] ?? '');
            if ($email === '' && self::covers($legacy, $domain)) {
                $email = $legacy;
            }
            if ($email === '') {
                $email = self::defaultFor($domain, $validation['email_validation'][$domain] ?? []);
            }
            $emails[] = $email;
        }
        return $emails;
    }

    /**
     * Prefer the addresses ZeroSSL says it accepts, taking the one on the
     * shortest (= primary) domain; otherwise work the primary domain out.
     *
     * @param list<string> $accepted
     */
    private static function defaultFor(string $domain, array $accepted): string
    {
        $candidates = array_filter(
            $accepted,
            fn($email) => is_string($email) && str_starts_with(strtolower($email), self::DEFAULT_MAILBOX . '@')
        );
        if ($candidates) {
            usort($candidates, fn($a, $b) => strlen($a) <=> strlen($b));
            return $candidates[0];
        }
        return self::DEFAULT_MAILBOX . '@' . self::primaryDomain($domain);
    }

    /** Whether the address is on the domain itself or on one of its parents. */
    private static function covers(string $email, string $domain): bool
    {
        $at = strrpos($email, '@');
        if ($at === false) {
            return false;
        }
        $host = strtolower(substr($email, $at + 1));
        return $host !== '' && str_ends_with('.' . strtolower($domain), '.' . $host);
    }

    private static function primaryDomain(string $domain): string
    {
        $parts = explode('.', strtolower($domain));
        $count = count($parts);
        $keep  = $count > 2
            && strlen($parts[$count - 1]) === 2
            && in_array($parts[$count - 2], self::SECOND_LEVEL_SUFFIXES, true) ? 3 : 2;
        return implode('.', array_slice($parts, -$keep));
    }
}
