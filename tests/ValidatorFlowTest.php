<?php

declare(strict_types=1);

namespace Kip\Tests;

use Kip\App;
use Kip\Testing\TestClient;
use PHPUnit\Framework\TestCase;

final class ValidatorFlowTest extends TestCase
{
    private TestClient $client;

    protected function setUp(): void
    {
        $app = new App([
            'env' => 'dev',
            'controller_namespace' => 'Kip\\Tests\\Fixtures\\ValidatorControllers\\',
            'views' => __DIR__ . '/Fixtures/views',
        ]);
        $this->client = new TestClient($app);
    }

    public function test_failed_post_re_renders_with_422_and_escaped_old_input(): void
    {
        $res = $this->client->postWithToken('/signup/store', ['name' => '<script>x</script>', 'email' => 'nope']);
        $this->assertSame(422, $res->status);
        $this->assertStringContainsString('value="&lt;script&gt;x&lt;/script&gt;"', $res->body);
        $this->assertStringContainsString('Email must be an email address.', $res->body);
        $this->assertStringNotContainsString('<script>', $res->body);
    }

    public function test_valid_post_redirects(): void
    {
        $res = $this->client->postWithToken('/signup/store', ['name' => 'Ada', 'email' => 'ada@example.com', 'is_admin' => '1']);
        $this->assertSame(302, $res->status);
        $this->assertSame('/signup/done?n=Ada', $res->headers['Location'] ?? null);
    }

    public function test_csrf_still_guards_the_form(): void
    {
        // A headerless guest POST is admitted by design (src/App.php sameOriginProof); send the cross-site evidence a browser would, as tests/AppTest.php test_post_without_token_rejected does.
        $res = $this->client->post('/signup/store', ['name' => 'Ada', 'email' => 'ada@example.com'], ['sec-fetch-site' => 'cross-site']);
        $this->assertSame(403, $res->status);
        $this->assertStringContainsString('Cross-site request rejected', $res->body);
    }
}
