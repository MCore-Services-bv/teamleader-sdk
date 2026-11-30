<?php

declare(strict_types=1);

namespace McoreServices\TeamleaderSDK\Tests\Feature\Webhooks;

use Illuminate\Support\Facades\Route;
use McoreServices\TeamleaderSDK\Exceptions\ConfigurationException;
use McoreServices\TeamleaderSDK\Facades\Teamleader;
use McoreServices\TeamleaderSDK\Tests\TestCase;
use McoreServices\TeamleaderSDK\Webhooks\WebhookUrls;
use PHPUnit\Framework\Attributes\Group;

/**
 * v3.8 (§D): each connection's webhook URL and the token in it — computed
 * from the key, never stored.
 */
#[Group('webhooks')]
final class WebhookUrlsTest extends TestCase
{
    public function test_the_token_is_stable_and_differs_per_connection(): void
    {
        $token = WebhookUrls::token('brand-a');

        $this->assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $token);
        $this->assertSame($token, WebhookUrls::token('brand-a'));
        $this->assertNotSame($token, WebhookUrls::token('brand-b'));
        $this->assertTrue(WebhookUrls::verify('brand-a', $token));
        $this->assertFalse(WebhookUrls::verify('brand-b', $token));
        $this->assertFalse(WebhookUrls::verify('brand-a', ''));
    }

    public function test_the_token_changes_with_the_key(): void
    {
        $withAppKey = WebhookUrls::token('brand-a');

        config(['teamleader.webhooks.secret' => 'a-secret-of-our-own']);

        $this->assertNotSame($withAppKey, WebhookUrls::token('brand-a'));
        $this->assertFalse(WebhookUrls::verify('brand-a', $withAppKey));
    }

    public function test_without_any_key_it_says_what_to_set(): void
    {
        config(['app.key' => '', 'teamleader.webhooks.secret' => null]);

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('APP_KEY');

        WebhookUrls::token('brand-a');
    }

    public function test_the_url_is_the_route_plus_connection_and_token(): void
    {
        Route::teamleaderWebhooks('/webhooks/teamleader');

        $this->assertSame('http://localhost/webhooks/teamleader', WebhookUrls::base());
        $this->assertSame('http://localhost/webhooks/teamleader/brand-a/'.WebhookUrls::token('brand-a'), WebhookUrls::for('brand-a'));
        $this->assertSame(WebhookUrls::for('default'), Teamleader::fake()->connection()->webhookUrl());
    }

    public function test_a_configured_url_replaces_the_routes(): void
    {
        config(['teamleader.webhooks.url' => 'https://tunnel.example/webhooks/teamleader/']);

        $this->assertSame('https://tunnel.example/webhooks/teamleader', WebhookUrls::base());
        $this->assertStringStartsWith('https://tunnel.example/webhooks/teamleader/brand-a/', WebhookUrls::for('brand-a'));
    }

    public function test_the_route_is_found_under_a_group_prefix(): void
    {
        Route::prefix('api')->name('api.')->group(function () {
            Route::teamleaderWebhooks('/hooks/teamleader');
        });
        app('router')->getRoutes()->refreshNameLookups();

        $this->assertNotNull(WebhookUrls::route());
        $this->assertSame('http://localhost/api/hooks/teamleader', WebhookUrls::base());
    }

    public function test_without_the_route_or_a_url_it_says_how_to_add_it(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('Route::teamleaderWebhooks');

        WebhookUrls::base();
    }

    public function test_the_connection_is_read_back_only_from_this_applications_urls(): void
    {
        $base = 'https://app.test/webhooks/teamleader';

        $this->assertSame('brand-a', WebhookUrls::connectionIn($base.'/brand-a/abc123', $base));
        $this->assertSame('site-01J9 X', WebhookUrls::connectionIn($base.'/site-01J9%20X/abc123', $base));
        $this->assertNull(WebhookUrls::connectionIn('https://other.test/webhooks/teamleader/brand-a/abc', $base));
        $this->assertNull(WebhookUrls::connectionIn('https://app.test/webhooks/teamleader-old/brand-a/abc', $base));
        $this->assertNull(WebhookUrls::connectionIn($base.'/brand-a', $base));
        $this->assertNull(WebhookUrls::connectionIn($base.'/brand-a/abc/extra', $base));
    }
}
