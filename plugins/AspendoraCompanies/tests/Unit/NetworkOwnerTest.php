<?php

namespace Piwik\Plugins\AspendoraCompanies\tests\Unit;

use PHPUnit\Framework\TestCase;
use Piwik\Plugins\AspendoraCompanies\NetworkOwner;

/**
 * @group AspendoraCompanies
 * @group Plugins
 */
class NetworkOwnerTest extends TestCase
{
    public function testOriginQuery(): void
    {
        $this->assertSame('208.179.95.origin.asn.cymru.com', NetworkOwner::originQuery('95.179.208'));
        $this->assertSame('1.0.0.0.8.b.d.0.1.0.0.2.origin6.asn.cymru.com', NetworkOwner::originQuery('2001:db8:1'));
        $this->assertNull(NetworkOwner::originQuery('not a prefix'));
        $this->assertNull(NetworkOwner::originQuery('300.1.2'));
    }

    public function testParseAnswers(): void
    {
        $this->assertSame(20473, NetworkOwner::parseOrigin('20473 | 95.179.208.0/20 | FR | ripencc | 2018-08-01'));
        $this->assertSame(64500, NetworkOwner::parseOrigin('64500 64501 | 192.0.2.0/24 | US | arin |'));
        $this->assertNull(NetworkOwner::parseOrigin(''));
        $this->assertSame(
            'AS-VULTR - The Constant Company, LLC, US',
            NetworkOwner::parseName('20473 | US | arin | 2001-06-15 | AS-VULTR - The Constant Company, LLC, US')
        );
        $this->assertNull(NetworkOwner::parseName(''));
    }

    public function testDataCentreOwnersSeenInProduction(): void
    {
        foreach (
            [
                'AS-VULTR - The Constant Company, LLC, US', 'INT-NETWORK - IP Volume inc, SC',
                'AMAZON-02 - Amazon.com, Inc., US', 'FACEBOOK - Meta Platforms, Inc., US',
                'MICROSOFT-CORP-MSN-AS-BLOCK - Microsoft Corporation, US', 'OVH - OVH SAS, FR',
                'CHINATELECOM-Chongqing-IDC - Chongqing Telecom, CN', 'EGIHOSTING - EGIHosting, US',
            ] as $owner
        ) {
            $this->assertTrue(NetworkOwner::isDataCentre($owner), $owner);
        }
    }

    public function testNetworksPeopleBrowseThroughAreNotDataCentres(): void
    {
        foreach (
            [
                'ATT-INTERNET4 - AT&T Enterprises, LLC, US', 'COMCAST-7922 - Comcast Cable Communications, LLC, US',
                'CLOUDFLARENET - Cloudflare, Inc., US', 'AKAMAI-ASN1 - Akamai International B.V., NL',
                'FASTLY - Fastly, Inc., US', 'ZSCALER-SJC1 - ZSCALER, INC., US', 'M247 - M247 Europe SRL, RO',
                'GOOGLE-FIBER - Google Fiber Inc., US', 'AS-EFTL - Ezee Fiber, US', 'UVM-EDU-AS - University of Vermont, US',
                'CHINANET-BACKBONE - No.31,Jin-rong Street, CN', '', null,
            ] as $owner
        ) {
            $this->assertFalse(NetworkOwner::isDataCentre($owner), (string) $owner);
        }
    }
}
