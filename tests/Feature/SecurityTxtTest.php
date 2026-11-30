<?php

namespace Tests\Feature;

use Illuminate\Support\Carbon;
use Tests\TestCase;

class SecurityTxtTest extends TestCase
{
    public function test_security_txt_names_a_contact_and_a_policy_and_has_not_expired(): void
    {
        $response = $this->get('/.well-known/security.txt')->assertOk();

        $this->assertStringStartsWith('text/plain', (string) $response->headers->get('Content-Type'));
        $body = (string) $response->getContent();
        $this->assertMatchesRegularExpression('/^Contact: mailto:\S+@\S+$/m', $body);
        $this->assertMatchesRegularExpression('/^Policy: https:\/\/\S+$/m', $body);

        preg_match('/^Expires: (\S+)$/m', $body, $expires);
        $this->assertNotEmpty($expires, 'security.txt must carry Expires');
        $this->assertTrue(Carbon::parse($expires[1])->isFuture(), 'security.txt has expired: move Expires in routes/web.php forward a year');
    }
}
