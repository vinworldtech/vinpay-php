<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Tests\Laravel;

use Illuminate\Cache\Events\CacheHit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Orchestra\Testbench\TestCase;
use VinWorld\VinPay\Data\CheckoutInput;
use VinWorld\VinPay\Data\Customer;
use VinWorld\VinPay\ErrorCode;
use VinWorld\VinPay\Laravel\VinPayManager;
use VinWorld\VinPay\Laravel\VinPayServiceProvider;
use VinWorld\VinPay\Money;
use VinWorld\VinPay\ProviderName;
use VinWorld\VinPay\Testing\FakeProvider;
use VinWorld\VinPay\VinPay;
use VinWorld\VinPay\VinPayException;

final class LaravelTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [VinPayServiceProvider::class];
    }

    private function resolveError(): ErrorCode
    {
        try {
            $this->app->make(VinPay::class);
        } catch (VinPayException $error) {
            return $error->errorCode;
        }
        self::fail('expected a VinPayException');
    }

    public function testTheDefaultClientIsResolvedFromConfigOnce(): void
    {
        config(['vinpay.providers.paystack.api_key' => 'rk_test_x']);
        $pay = $this->app->make(VinPay::class);
        self::assertSame(ProviderName::Paystack, $pay->providerName());
        self::assertSame($pay, $this->app->make(VinPay::class));
        self::assertSame($pay, $this->app->make(VinPayManager::class)->using('paystack'));
    }

    public function testAnotherProviderCanBeUsedNextToTheDefault(): void
    {
        config([
            'vinpay.default' => 'flutterwave',
            'vinpay.providers.flutterwave.secret_key' => 'FLWSECK_TEST-x', // gitleaks:allow
            'vinpay.providers.monnify' => ['api_key' => 'MK_TEST_X', 'secret_key' => 'made-up', 'contract_code' => '1'], // gitleaks:allow
        ]);
        $manager = $this->app->make(VinPayManager::class);
        self::assertSame(ProviderName::Flutterwave, $manager->using()->providerName());
        self::assertSame(ProviderName::Monnify, $manager->using('monnify')->providerName());
    }

    public function testAMissingKeyOrAnUnexpectedEnvironmentFailsWhenResolved(): void
    {
        self::assertSame(ErrorCode::AuthFailed, $this->resolveError());
        config(['vinpay.providers.paystack.api_key' => 'rk_test_x', 'vinpay.expect_environment' => 'live']);
        self::assertSame(ErrorCode::InvalidInput, $this->resolveError());
        config(['vinpay.default' => 'stripe']);
        self::assertSame(ErrorCode::InvalidInput, $this->resolveError());
    }

    public function testMonnifysTokenIsSharedThroughLaravelsCache(): void
    {
        config(['cache.default' => 'array', 'vinpay.timeout_ms' => 200, 'vinpay.providers.monnify' => [
            'api_key' => 'MK_TEST_X', // gitleaks:allow
            'secret_key' => 'made-up',
            'contract_code' => '1',
            // Nothing listens here: a stored token means no login is tried, and the call itself fails.
            'base_url' => 'http://127.0.0.1:1',
        ]]);
        $key = 'vinpay_monnify_' . substr(hash('sha256', 'http://127.0.0.1:1|' . base64_encode('MK_TEST_X:made-up')), 0, 40); // gitleaks:allow
        Cache::put($key, ['token' => 't', 'expires_at' => time() + 60], 60);
        $hits = [];
        Event::listen(static function (CacheHit $event) use (&$hits): void {
            $hits[] = $event->key;
        });
        try {
            $this->app->make(VinPayManager::class)->using('monnify')->banks->list();
            self::fail('nothing answers at this address');
        } catch (VinPayException $error) {
            self::assertSame(ErrorCode::ProviderUnavailable, $error->errorCode);
        }
        self::assertContains($key, $hits);
    }

    public function testAnAppCanTestAgainstTheFakeProvider(): void
    {
        $fake = new FakeProvider();
        $this->app->instance(VinPay::class, VinPay::fromProvider($fake));
        $pay = $this->app->make(VinPay::class);
        $pay->checkout->create(new CheckoutInput('ord_1', Money::kobo(500), new Customer('a@b.co'), 'https://a.test/r'));
        $fake->complete('ord_1');

        // The way a controller reads a webhook.
        $webhook = $fake->webhookFor('ord_1');
        $request = Request::create('/webhooks/pay', 'POST', content: $webhook->body);
        $request->headers->add($webhook->headers);
        self::assertSame('ord_1', $pay->webhooks->parse($request->getContent(), $request->headers)->reference);
    }

    public function testTheConfigIsPublishable(): void
    {
        $paths = VinPayServiceProvider::pathsToPublish(VinPayServiceProvider::class, 'vinpay-config');
        self::assertCount(1, $paths);
        self::assertFileExists((string) array_key_first($paths));
        self::assertSame('vinpay.php', basename((string) reset($paths)));
    }
}
