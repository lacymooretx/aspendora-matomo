<?php

namespace Piwik\Plugins\AspendoraIdentity\tests\Unit;

use PHPUnit\Framework\TestCase;
use Piwik\Plugins\AspendoraIdentity\CrmLinkCode;

/**
 * @group AspendoraIdentity
 * @group Unit
 */
class CrmLinkCodeTest extends TestCase
{
    public function testNormaliseAcceptsOnlyLinkCodes(): void
    {
        $this->assertSame('cabcde12345', CrmLinkCode::normalise(' CABCDE12345 '));
        $this->assertNull(CrmLinkCode::normalise('cabcde1234'));      // 10 chars
        $this->assertNull(CrmLinkCode::normalise('xabcde12345'));     // wrong prefix
        $this->assertNull(CrmLinkCode::normalise('cabcde-2345'));
        $this->assertNull(CrmLinkCode::normalise('bing.com'));
        $this->assertNull(CrmLinkCode::normalise(null));
    }

    public function testCodeOfVisitPrefersUserIdThenCampaignKeyword(): void
    {
        $this->assertSame(['cabcde12345', 'uid'], CrmLinkCode::codeOfVisit('crm:cabcde12345', 'czzzzz99999', 6));
        $this->assertSame(['czzzzz99999', 'campaign'], CrmLinkCode::codeOfVisit('sha256:ab', 'czzzzz99999', 6));
        // a keyword that only looks like a code but is not a campaign visit (e.g. a search keyword)
        $this->assertSame([null, null], CrmLinkCode::codeOfVisit(null, 'czzzzz99999', 2));
        $this->assertSame([null, null], CrmLinkCode::codeOfVisit('crm:nope', null, 6));
    }

    public function testCloudNetworks(): void
    {
        $this->assertTrue(CrmLinkCode::isCloudNetwork('amazonaws.com ec2-44-203-27-1.compute-1.amazonaws.com'));
        $this->assertTrue(CrmLinkCode::isCloudNetwork('googleusercontent.com'));
        $this->assertTrue(CrmLinkCode::isCloudNetwork('AWS'));
        $this->assertFalse(CrmLinkCode::isCloudNetwork('Lawson Products'));        // "aws" inside a word
        $this->assertFalse(CrmLinkCode::isCloudNetwork('ABC Computer Services LLC'));
        $this->assertFalse(CrmLinkCode::isCloudNetwork('Colonial Pipeline'));      // "colo" inside a word
        $this->assertFalse(CrmLinkCode::isCloudNetwork(null));
        $this->assertFalse(CrmLinkCode::isCloudNetwork(''));
    }

    public function testClassify(): void
    {
        $this->assertSame([CrmLinkCode::SCANNER, 'burst'], CrmLinkCode::classify('uid', 300, 5, null, true));
        $this->assertSame([CrmLinkCode::SCANNER, 'cloud network'], CrmLinkCode::classify('campaign', 15, 2, 'amazonaws.com'));
        $this->assertSame([CrmLinkCode::PERSON, 'interacted'], CrmLinkCode::classify('uid', 0, 1, 'Acme Corp'));
        $this->assertSame([CrmLinkCode::PERSON, 'time on site'], CrmLinkCode::classify('campaign', 10, 1, null));
        $this->assertSame([CrmLinkCode::PERSON, 'pages'], CrmLinkCode::classify('campaign', 0, 2, null));
        $this->assertSame([CrmLinkCode::PENDING, 'too early'], CrmLinkCode::classify('campaign', 0, 1, null, false, 60));
        $this->assertSame([CrmLinkCode::SCANNER, 'no engagement'], CrmLinkCode::classify('campaign', 9, 1, null, false, 3600));
    }

    public function testBurstNeedsMoreThanThreeVisitsInTenMinutes(): void
    {
        $t = 1_800_000_000;
        $this->assertSame([], CrmLinkCode::burstVisits([1 => $t, 2 => $t + 10, 3 => $t + 20]));
        $burst = CrmLinkCode::burstVisits([1 => $t, 2 => $t + 10, 3 => $t + 20, 4 => $t + 599, 5 => $t + 5000]);
        ksort($burst);
        $this->assertSame([1 => true, 2 => true, 3 => true, 4 => true], $burst);
        // spread over hours: no burst
        $this->assertSame([], CrmLinkCode::burstVisits([1 => $t, 2 => $t + 700, 3 => $t + 1400, 4 => $t + 2100]));
    }

    /** The CRM session's dry run on 2026-12-14 data: Matomo must not be looser. */
    public function testMatchesCrmVerdictsOnProductionShapes(): void
    {
        // ckar9gsx7dk: 0 s, 1 page, hours ago -> scanner
        $this->assertSame(CrmLinkCode::SCANNER, CrmLinkCode::classify('campaign', 0, 1, null)[0]);
        // cj9xsd9g6h0: 3 pages -> person; c2l1raf10or: 2 pages -> person
        $this->assertSame(CrmLinkCode::PERSON, CrmLinkCode::classify('campaign', 0, 3, null)[0]);
        $this->assertSame(CrmLinkCode::PERSON, CrmLinkCode::classify('campaign', 0, 2, null)[0]);
    }

    public function testSanitiseLookupKeepsNoContactDetails(): void
    {
        $out = CrmLinkCode::sanitiseLookup([
            'type' => 'Lead', 'id' => 'abc', 'name' => 'Pat Example', 'company' => 'Acme', 'title' => 'CFO',
            'email' => 'pat@example.com', 'emailAddress' => 'pat@example.com', 'phone' => '+15555550100',
            'phoneNumber' => '+15555550100', 'isClient' => false, 'score' => '42',
            'crmUrl' => 'https://crm.aspendora.com/#Lead/view/abc', 'sequence' => ['nested'],
        ]);
        $this->assertSame('Pat Example', $out['name']);
        $this->assertSame(42, $out['score']);
        $this->assertSame(0, $out['is_client']);
        $this->assertNull($out['sequence']);
        $flat = json_encode($out);
        $this->assertStringNotContainsString('pat@example.com', $flat);
        $this->assertStringNotContainsString('5555550100', $flat);
        $this->assertSame('https://crm.aspendora.com/#Lead/view/abc', $out['crm_url']);
        $this->assertNull(CrmLinkCode::sanitiseLookup(['crmUrl' => 'javascript:alert(1)'])['crm_url']);
        $this->assertNull(CrmLinkCode::sanitiseLookup(['type' => 'Account'])['crm_type']);
    }
}
