<?php

namespace Tests\Unit;

use App\Support\LeadChannel;
use PHPUnit\Framework\TestCase;

class LeadChannelTest extends TestCase
{
    /** @dataProvider cases */
    public function test_channel(array $tracking, string $channel): void
    {
        $this->assertSame($channel, LeadChannel::derive($tracking)['channel']);
    }

    public static function cases(): array
    {
        return [
            'google ads click id' => [['gclid' => 'x', 'first_source' => 'Direct'], 'ppc'],
            'bing ads click id' => [['msclkid' => 'x'], 'ppc'],
            'site PPC medium' => [['first_source' => 'Google', 'first_medium' => 'PPC'], 'ppc'],
            'facebook paid utm' => [['first_source' => 'facebook', 'first_medium' => 'paid_social'], 'ppc'],
            'facebook organic' => [['first_source' => 'Facebook', 'first_medium' => 'Social'], 'smm'],
            'instagram utm' => [['first_source' => 'instagram', 'first_medium' => 'social'], 'smm'],
            'google organic' => [['first_source' => 'Google', 'first_medium' => 'Organic'], 'seo'],
            'newsletter' => [['first_source' => 'newsletter', 'first_medium' => 'email'], 'email'],
            'referral site' => [['first_source' => 'Referral'], 'referral'],
            'direct' => [['first_source' => 'Direct'], 'direct'],
            'only referrer google' => [['referrer' => 'https://www.google.com/'], 'seo'],
            'only referrer facebook' => [['referrer' => 'https://m.facebook.com/'], 'smm'],
            'nothing' => [[], 'direct'],
            'internal last touch ignored' => [['last_source' => 'Referral'], 'direct'],
        ];
    }

    public function test_campaign_prefers_first_touch(): void
    {
        $r = LeadChannel::derive(['gclid' => 'x', 'first_campaign' => 'spring', 'last_campaign' => 'later']);
        $this->assertSame('spring', $r['campaign']);
    }
}
