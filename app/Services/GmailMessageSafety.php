<?php

namespace App\Services;

/** Conservative transport checks, not a model decision about who may receive mail. */
class GmailMessageSafety
{
    public function allows(array $message, string $mailbox, string $raw): bool
    {
        if (! filter_var($message['sender'] ?? '', FILTER_VALIDATE_EMAIL)
            || strcasecmp($message['sender'], $mailbox) === 0
            || array_intersect($message['labelIds'] ?? [], ['SENT', 'DRAFT', 'SPAM', 'TRASH', 'CATEGORY_PROMOTIONS', 'CATEGORY_SOCIAL', 'CATEGORY_FORUMS'])
            || count($message['toRecipients'] ?? []) !== 1 || ! empty($message['ccRecipients'])
            || strcasecmp($message['toRecipients'][0] ?? '', $mailbox) !== 0
            || ! empty($message['attachmentIds']) || ! empty($message['attachments'])
            || mb_strlen($message['plaintextBody'] ?? '') > 16000) { return false; }
        if (! str_contains($raw, "\n")) {
            $raw = base64_decode(strtr($raw, '-_', '+/'), true) ?: '';
        }
        $head = preg_split('/\r?\n\r?\n/', $raw, 2)[0] ?? '';
        $head = preg_replace('/\r?\n[ \t]+/', ' ', $head);
        $headers = [];
        foreach (preg_split('/\r?\n/', $head) as $line) {
            if (str_contains($line, ':')) {
                [$key, $value] = explode(':', $line, 2);
                $headers[strtolower(trim($key))][] = trim($value);
            }
        }
        if (! isset($headers['from'], $headers['message-id'])) { return false; }
        foreach (['list-id', 'list-unsubscribe', 'x-auto-response-suppress', 'x-autoreply', 'x-autorespond'] as $name) {
            if (isset($headers[$name])) { return false; }
        }
        if (isset($headers['auto-submitted']) && strtolower($headers['auto-submitted'][0]) !== 'no') { return false; }
        if (preg_match('/bulk|list|junk/i', implode(' ', $headers['precedence'] ?? []))) { return false; }
        if (($headers['return-path'][0] ?? null) === '<>') { return false; }
        if (preg_match('/(?:no[._-]?reply|mailer-daemon|postmaster)@/i', $message['sender'])) { return false; }
        if (isset($headers['reply-to']) && stripos($headers['reply-to'][0], $message['sender']) === false) { return false; }
        // Use the first Gmail-added authentication result; never trust a model's assertion.
        $auth = $headers['authentication-results'][0] ?? '';
        return preg_match('/^mx\.google\.com\s*;/i', $auth) === 1
            && preg_match('/\bdmarc=pass\b/i', $auth) === 1;
    }
}
