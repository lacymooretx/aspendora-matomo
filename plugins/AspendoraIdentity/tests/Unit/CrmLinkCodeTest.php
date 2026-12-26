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

    public function testClassifyIsTimeOnly(): void
    {
        $this->assertSame([CrmLinkCode::SCANNER, 'burst'], CrmLinkCode::classify(300, true));
        $this->assertSame([CrmLinkCode::PERSON, 'time on site'], CrmLinkCode::classify(10));
        $this->assertSame([CrmLinkCode::PENDING, 'too early'], CrmLinkCode::classify(9, false, 60));
        $this->assertSame([CrmLinkCode::SCANNER, 'under 10 s'], CrmLinkCode::classify(9, false, 3600));
    }

    public function testDataCentreBotNeedsCloudAndUnderTenSeconds(): void
    {
        $this->assertTrue(CrmLinkCode::isDataCentreBot('amazonaws.com', 0));
        $this->assertFalse(CrmLinkCode::isDataCentreBot('amazonaws.com', 45));   // e.g. a person behind a cloud proxy
        $this->assertFalse(CrmLinkCode::isDataCentreBot('Acme Corp', 0));
        $this->assertFalse(CrmLinkCode::isDataCentreBot(null, 0));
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

    /** Production visit 6665 (2026-12-15): 37 s inside a burst, seen as the burst crossed the window edge. */
    public function testBurstStaysABurstWhenItAgesOutOfTheWindow(): void
    {
        $t = 1_800_000_000;
        $visits = [
            1 => ['code' => 'cabcde12345', 'start' => $t - 60, 'last' => $t - 60, 'seconds' => 0],
            2 => ['code' => 'cabcde12345', 'start' => $t - 50, 'last' => $t - 50, 'seconds' => 0],
            3 => ['code' => 'cabcde12345', 'start' => $t - 40, 'last' => $t - 40, 'seconds' => 0],
            4 => ['code' => 'cabcde12345', 'start' => $t - 30, 'last' => $t + 7, 'seconds' => 37],
            5 => ['code' => 'czzzzz99999', 'start' => $t - 30, 'last' => $t + 7, 'seconds' => 37],
        ];
        // only 4 and 5 are still in the window; 1-3 count as neighbours of 4 but not of 5 (another code)
        $this->assertSame(
            [4 => [CrmLinkCode::SCANNER, 'burst'], 5 => [CrmLinkCode::PERSON, 'time on site']],
            CrmLinkCode::classifyWindow($visits, $t, $t + 259200)
        );
    }

    /** Production on 2026-12-14, as Lacy reviewed it: none of the coded visits was a person. */
    public function testMatchesCrmVerdictsOnProductionShapes(): void
    {
        // Josh Cole cj9xsd9g6h0: 3 pages in 2 s (Quincy, WA); Scott Kammerer c2l1raf10or: 2 pages in 1 s (Ashburn, VA)
        $this->assertSame(CrmLinkCode::SCANNER, CrmLinkCode::classify(2)[0]);
        $this->assertSame(CrmLinkCode::SCANNER, CrmLinkCode::classify(1)[0]);
        // ckar9gsx7dk: 0 s
        $this->assertSame(CrmLinkCode::SCANNER, CrmLinkCode::classify(0)[0]);
        // the Phase 3 test click: 22 s
        $this->assertSame(CrmLinkCode::PERSON, CrmLinkCode::classify(22)[0]);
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
