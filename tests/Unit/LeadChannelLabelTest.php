<?php

namespace Tests\Unit;

use App\Support\LeadChannel;
use PHPUnit\Framework\TestCase;

class LeadChannelLabelTest extends TestCase
{
    public function test_every_derived_channel_has_a_label_and_badge(): void
    {
        foreach (['ppc', 'smm', 'seo', 'email', 'referral', 'direct', 'other'] as $c) {
            $this->assertArrayHasKey($c, LeadChannel::LABELS);
            $this->assertArrayHasKey($c, LeadChannel::BADGES);
        }
    }

    public function test_label_handles_known_unknown_and_empty(): void
    {
        $this->assertSame('PPC (Paid Ads)', LeadChannel::label('ppc'));
        $this->assertSame('SEO (Organic Search)', LeadChannel::label('seo'));
        $this->assertSame('Affiliate', LeadChannel::label('affiliate'));
        $this->assertSame('-', LeadChannel::label(null));
        $this->assertSame('secondary', LeadChannel::badge('affiliate'));
    }
}
