<?php

namespace App\Modules\Tracking\Support;

/**
 * docs/21-open-click-tracking.md §21.5 — "Bot Filtering", user-agent
 * heuristics: "known scanner/bot user-agent patterns ... are ... excluded
 * from headline 'unique opens' metrics".
 *
 * This work package has no `message_events` table (see
 * TrackingRenderer's docblock for why), so there is no "record but flag
 * is_likely_bot=true, still visible in raw data" split to implement —
 * instead a detected bot/prefetcher hit is filtered before any counter is
 * touched at all (open_count/opened_at/status untouched), which is the
 * simplest correct behaviour available without that table.
 *
 * The doc describes this as "configurable list in Settings"; wiring an
 * actual Settings-backed list is out of this WP's scope (no Settings UI
 * touchpoint was part of the WP-21 task list) — the pattern list below is
 * a static, code-level default covering the dominant real-world sources
 * of inflated automated opens and is the integration point for a future
 * Settings-driven override.
 */
class BotUserAgentDetector
{
    /**
     * Case-insensitive substrings matched against the request's
     * `User-Agent` header. Covers:
     * - Apple Mail Privacy Protection's prefetch proxy (fetches every
     *   image at delivery time regardless of whether the recipient ever
     *   opens the message; a genuine proxy fetch is counted apart through
     *   {@see AppleMppDetector::bypassesBotFilter()}).
     * - Corporate/security email gateway scanners that prefetch links and
     *   images to scan for malware before delivery.
     * - Link-preview fetchers.
     *
     * Mailbox providers' image proxies are NOT bots: Gmail
     * (`GoogleImageProxy`), Yahoo (`YahooMailProxy`) and Outlook.com load the
     * pixel through their own servers when the recipient opens the message,
     * so they are real opens. Filtering `GoogleImageProxy` discarded every
     * Gmail open.
     */
    private const BOT_UA_PATTERNS = [
        'applemailproxy',
        'apple-mail/',
        'yahoo! slurp',
        'proofpoint',
        'mimecast',
        'barracuda',
        'symantec',
        'messagelabs',
        'outlook-ews',
        'facebookexternalhit',
        'crawler',
        'spider',
        'scanner',
        'linkpreview',
        'link preview',
    ];

    /**
     * Generic crawler names ending in "bot" (Googlebot/2.1, bingbot,
     * Slackbot-LinkExpanding, YandexBot …): a word ending, not any substring
     * "bot", so a real client whose name merely contains it is not dropped.
     */
    private const BOT_UA_REGEX = '/bot\b/i';

    /**
     * A missing/empty User-Agent is itself treated as suspicious: every
     * real mail client renders the pixel `<img>` via its own HTTP client,
     * which always sends a non-empty User-Agent, whereas bare
     * scanner/prefetch tooling frequently omits it.
     */
    public function isBot(?string $userAgent): bool
    {
        $userAgent = trim((string) $userAgent);

        if ($userAgent === '') {
            return true;
        }

        $haystack = mb_strtolower($userAgent);

        foreach (self::BOT_UA_PATTERNS as $pattern) {
            if (str_contains($haystack, $pattern)) {
                return true;
            }
        }

        return preg_match(self::BOT_UA_REGEX, $userAgent) === 1;
    }
}
