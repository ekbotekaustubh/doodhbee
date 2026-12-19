<?php
declare(strict_types=1);

namespace App\Core;

final class InputValidator
{
    /**
     * Validate human/business display text (e.g. business_name, owner_name) against URLs and spam payloads.
     * Returns an error message if invalid, or null if acceptable.
     */
    public static function validateDisplayText(string $value, string $label = 'Field', int $maxLength = 150): ?string
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return "{$label} is required.";
        }

        if (mb_strlen($trimmed, 'UTF-8') > $maxLength) {
            return "{$label} must not exceed {$maxLength} characters.";
        }

        // Reject control characters / newlines (header/log injection)
        if (preg_match('/[\r\n\t\x00-\x1F\x7F]/', $trimmed)) {
            return "{$label} contains invalid characters.";
        }

        // Require at least 2 letters or digits
        if (!preg_match('/[\p{L}\p{N}]{2,}/u', $trimmed)) {
            return "Please enter a valid {$label}.";
        }

        // Reject URLs, domains with paths, and common spam link patterns
        if (preg_match('/(https?:\/\/|ftp:\/\/|www\.)/i', $trimmed)) {
            return "{$label} cannot contain website links or URLs.";
        }
        if (preg_match('/\b[a-z0-9][a-z0-9-]*\.(com|net|org|cc|ru|xyz|top|tk|ml|ga|cf|gq|info|biz|click|link|site|online|shop|store|icu|pw|club|vip|su|in)\b\s*(\/|\?|$)/i', $trimmed)) {
            return "{$label} cannot contain website links or URLs.";
        }

        // Reject spam markers: repeated spaced asterisks (* * *), tracking hashes (hs=...), long hex tokens, scam phrases
        if (preg_match('/(\*\s*){3,}/', $trimmed)) {
            return "{$label} contains disallowed spam formatting.";
        }
        if (preg_match('/\b(hs|ref|utm_source)=[a-z0-9_-]{8,}/i', $trimmed) || preg_match('/\b[a-f0-9]{24,}\b/i', $trimmed)) {
            return "{$label} contains disallowed spam text.";
        }
        if (preg_match('/\b(scam\s+service|crypto\s+recovery|casino|viagra|cialis|porn)\b/i', $trimmed)) {
            return "{$label} contains disallowed spam text.";
        }

        return null;
    }

    /**
     * Normalize a phone number for storage (strips spaces/dashes and +91 / leading 0 for 10-digit Indian numbers).
     */
    public static function normalizePhone(string $raw): string
    {
        $trimmed = trim($raw);
        $digits = preg_replace('/\D+/', '', $trimmed) ?? '';
        if (strlen($digits) === 10) {
            return $digits;
        }
        if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
            return substr($digits, 2);
        }
        if (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            return substr($digits, 1);
        }
        return $digits !== '' ? $digits : $trimmed;
    }

    /**
     * Return candidate phone strings to match against stored phone values during login/lookup.
     *
     * @return array<int, string>
     */
    public static function phoneLookupCandidates(string $raw): array
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return [];
        }

        $candidates = [$trimmed];
        $digits = preg_replace('/\D+/', '', $trimmed) ?? '';
        if ($digits !== '') {
            $candidates[] = $digits;
            if (strlen($digits) >= 10) {
                $last10 = substr($digits, -10);
                $candidates[] = $last10;
                $candidates[] = '0' . $last10;
                $candidates[] = '91' . $last10;
                $candidates[] = '+91' . $last10;
            }
        }

        return array_values(array_unique(array_filter($candidates, static fn(string $v): bool => $v !== '')));
    }
}
