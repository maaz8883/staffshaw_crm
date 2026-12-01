<?php

namespace App\Support;

/**
 * Works out which marketing channel a website lead came from, from the tracking the
 * brand site sends (first touch preferred, last touch as fallback, click ids, UTM).
 *
 *   ppc      paid ads: gclid / msclkid, or utm_medium cpc/ppc/paid…, or medium "PPC"
 *   smm      social media without a paid marker (Facebook, Instagram, LinkedIn, TikTok…)
 *   seo      organic search (Google/Bing referrer, medium "organic")
 *   email    email campaigns
 *   referral another website
 *   direct   typed in / bookmark / unknown
 */
class LeadChannel
{
    public const LABELS = [
        'ppc' => 'PPC (Paid Ads)',
        'smm' => 'SMM (Social Media)',
        'seo' => 'SEO (Organic Search)',
        'email' => 'Email',
        'referral' => 'Referral',
        'direct' => 'Direct',
        'other' => 'Other',
    ];

    public const BADGES = [
        'ppc' => 'danger',
        'smm' => 'primary',
        'seo' => 'success',
        'email' => 'info',
        'referral' => 'warning',
        'direct' => 'secondary',
        'other' => 'secondary',
    ];

    public static function label(?string $channel): string
    {
        return $channel ? (self::LABELS[$channel] ?? ucfirst($channel)) : '-';
    }

    public static function badge(?string $channel): string
    {
        return self::BADGES[$channel] ?? 'secondary';
    }

    private const PAID_MEDIUMS = ['cpc', 'ppc', 'paid', 'paidsocial', 'paid_social', 'paid-social', 'cpm', 'ads', 'display', 'sponsored'];

    private const SOCIAL = ['facebook', 'fb', 'instagram', 'ig', 'linkedin', 'tiktok', 'twitter', 'x', 'pinterest', 'youtube', 'snapchat', 'reddit', 'meta'];

    private const SEARCH = ['google', 'bing', 'yahoo', 'duckduckgo', 'yandex', 'baidu'];

    /**
     * @return array{channel: string, platform: string|null, campaign: string|null}
     */
    public static function derive(array $t): array
    {
        $low = fn ($v) => strtolower(trim((string) ($v ?? '')));

        // Click ids are the strongest signal of a paid click.
        if (! empty($t['gclid'])) {
            return ['channel' => 'ppc', 'platform' => 'google', 'campaign' => self::campaign($t)];
        }
        if (! empty($t['msclkid'])) {
            return ['channel' => 'ppc', 'platform' => 'bing', 'campaign' => self::campaign($t)];
        }

        foreach (['first', 'last'] as $touch) {
            $source = $low($t["{$touch}_source"] ?? null);
            $medium = $low($t["{$touch}_medium"] ?? null);
            if ($source === '' && $medium === '') {
                continue;
            }
            if ($touch === 'last' && in_array($source, ['direct', 'referral'], true) && $medium === '') {
                break; // internal navigation overwrites last touch on many sites; not informative
            }

            $paid = in_array($medium, self::PAID_MEDIUMS, true);
            $social = in_array($source, self::SOCIAL, true) || in_array($medium, ['social', 'social-media', 'sm', 'smm'], true);
            $search = in_array($source, self::SEARCH, true);

            if ($paid) {
                return ['channel' => 'ppc', 'platform' => $source ?: null, 'campaign' => self::campaign($t)];
            }
            if ($social) {
                // fbclid alone appears on organic Facebook shares too, so it is not treated as paid.
                return ['channel' => 'smm', 'platform' => $source ?: null, 'campaign' => self::campaign($t)];
            }
            if ($search || $medium === 'organic') {
                return ['channel' => 'seo', 'platform' => $source ?: null, 'campaign' => self::campaign($t)];
            }
            if ($medium === 'email' || $source === 'email' || $source === 'newsletter') {
                return ['channel' => 'email', 'platform' => null, 'campaign' => self::campaign($t)];
            }
            if ($source === 'referral') {
                return ['channel' => 'referral', 'platform' => null, 'campaign' => null];
            }
            if ($source === 'direct') {
                return ['channel' => 'direct', 'platform' => null, 'campaign' => null];
            }

            return ['channel' => 'other', 'platform' => $source ?: null, 'campaign' => self::campaign($t)];
        }

        // Referrer as a last resort.
        $ref = $low($t['referrer'] ?? null);
        if ($ref !== '') {
            foreach (self::SEARCH as $s) {
                if (str_contains($ref, $s.'.')) {
                    return ['channel' => 'seo', 'platform' => $s, 'campaign' => null];
                }
            }
            foreach (['facebook.', 'instagram.', 'linkedin.', 'tiktok.', 't.co', 'pinterest.', 'youtube.'] as $s) {
                if (str_contains($ref, $s)) {
                    return ['channel' => 'smm', 'platform' => rtrim($s, '.'), 'campaign' => null];
                }
            }

            return ['channel' => 'referral', 'platform' => null, 'campaign' => null];
        }

        return ['channel' => 'direct', 'platform' => null, 'campaign' => null];
    }

    private static function campaign(array $t): ?string
    {
        foreach (['first_campaign', 'utm_campaign', 'last_campaign'] as $k) {
            $v = trim((string) ($t[$k] ?? ''));
            if ($v !== '') {
                return mb_substr($v, 0, 191);
            }
        }

        return null;
    }
}
