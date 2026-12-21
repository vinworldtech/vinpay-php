<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Providers\Monnify;

use Closure;
use Psr\SimpleCache\CacheInterface;
use VinWorld\VinPay\Data\Checkout;
use VinWorld\VinPay\Data\CheckoutInput;
use VinWorld\VinPay\Data\ResolvedAccount;
use VinWorld\VinPay\Data\Transaction;
use VinWorld\VinPay\Data\WebhookEvent;
use VinWorld\VinPay\Environment;
use VinWorld\VinPay\ErrorCode;
use VinWorld\VinPay\Http\HttpClient;
use VinWorld\VinPay\Http\HttpTransport;
use VinWorld\VinPay\Internal\Errors;
use VinWorld\VinPay\Internal\Headers;
use VinWorld\VinPay\Internal\JsonNumber;
use VinWorld\VinPay\Internal\Payload;
use VinWorld\VinPay\Internal\Webhook;
use VinWorld\VinPay\PaymentProvider;
use VinWorld\VinPay\ProviderName;
use VinWorld\VinPay\VinPayException;

final class MonnifyProvider implements PaymentProvider
{
    public const TEST_BASE_URL = 'https://sandbox.monnify.com';
    public const LIVE_BASE_URL = 'https://api.monnify.com';
    private const SIGNATURE_HEADER = 'monnify-signature';
    // Renew the access token a minute early, so a request never leaves with one about to expire.
    private const TOKEN_MARGIN_SECONDS = 60;

    private readonly Environment $environment;
    private readonly string $secretKey;
    private readonly string $contractCode;
    private readonly HttpClient $http;
    private readonly HttpClient $authHttp;
    private readonly TokenStore $tokens;
    private bool $usedStoredToken = false;

    /**
     * @param string $apiKey From Developers > API Keys & Contracts: `MK_TEST_...` or `MK_PROD_...`.
     * @param string $secretKey Shown next to the API key. It also verifies webhooks.
     * @param string $contractCode Shown next to the keys. Every checkout is created under it.
     * @param bool $allowUnsignedTestWebhooks Monnify does not sign sandbox webhooks. With a test key, set
     *                                        this to accept them, then confirm each payment with verify
     *                                        before giving value. Refused with a live key.
     * @param CacheInterface|null $cache Shares the access token between requests. Without one, every PHP
     *                                   request that calls Monnify logs in once.
     */
    public function __construct(
        #[\SensitiveParameter] string $apiKey,
        #[\SensitiveParameter] string $secretKey,
        string $contractCode,
        private readonly bool $allowUnsignedTestWebhooks = false,
        ?Environment $expectEnvironment = null,
        ?string $baseUrl = null,
        ?int $timeoutMs = null,
        ?HttpTransport $transport = null,
        ?CacheInterface $cache = null,
    ) {
        $this->environment = Environment::fromKey(ProviderName::Monnify, $apiKey);
        $this->environment->assertExpected(ProviderName::Monnify, $expectEnvironment);
        $apiKey = trim($apiKey);
        $this->secretKey = trim($secretKey);
        if ($this->secretKey === '') {
            throw new VinPayException(
                ErrorCode::AuthFailed,
                'The Monnify secret key is missing or empty',
                ProviderName::Monnify,
            );
        }
        $this->contractCode = trim($contractCode);
        if ($this->contractCode === '') {
            throw VinPayException::invalidInput(
                'The Monnify contract code is required: copy it from Developers > API Keys & Contracts',
            );
        }
        if ($allowUnsignedTestWebhooks && $this->environment === Environment::Live) {
            throw VinPayException::invalidInput('Unsigned webhooks can only be allowed with a test key (MK_TEST_...)');
        }

        $baseUrl ??= $this->environment === Environment::Live ? self::LIVE_BASE_URL : self::TEST_BASE_URL;
        $basic = base64_encode("{$apiKey}:{$this->secretKey}");
        // Named by a hash of the host and keys, so accounts never share a token and no key is stored.
        $cacheKey = 'vinpay_monnify_' . substr(hash('sha256', "{$baseUrl}|{$basic}"), 0, 40);
        $this->tokens = new TokenStore($cacheKey, $cache);
        $this->authHttp = new HttpClient(
            ProviderName::Monnify,
            $baseUrl,
            static fn (): array => ['Authorization' => "Basic {$basic}"],
            $transport,
            $timeoutMs,
        );
        $this->http = new HttpClient(
            ProviderName::Monnify,
            $baseUrl,
            fn (): array => ['Authorization' => "Bearer {$this->accessToken()}"],
            $transport,
            $timeoutMs,
        );
    }

    public function name(): ProviderName
    {
        return ProviderName::Monnify;
    }

    public function environment(): Environment
    {
        return $this->environment;
    }

    public function createCheckout(CheckoutInput $input): Checkout
    {
        $body = [
            'amount' => JsonNumber::naira($input->amount, 'Monnify'),
            'customerName' => $input->customer->name ?? $input->customer->email,
            'customerEmail' => $input->customer->email,
            'paymentReference' => $input->reference,
            'paymentDescription' => $input->description ?? "Payment {$input->reference}",
            'currencyCode' => $input->amount->currency->value,
            'contractCode' => $this->contractCode,
            'redirectUrl' => $input->callbackUrl,
        ];
        if ($input->metadata !== []) {
            $body['metaData'] = (object) $input->metadata;
        }
        try {
            $response = $this->withFreshToken(
                fn (): Payload => $this->http->post('/api/v1/merchant/transactions/init-transaction', $body),
            );
        } catch (VinPayException $error) {
            throw Errors::recode($error, ErrorCode::DuplicateReference, '/duplicate|already (been )?(used|exists)/i');
        }
        $data = self::expectBody($response, 'initialize');
        $reference = $data->id('paymentReference') ?? '';
        // Monnify asks merchants to check the echo: a tampered request could change what is charged.
        if ($reference !== $input->reference) {
            throw new VinPayException(
                ErrorCode::ProviderError,
                "Monnify returned reference \"{$reference}\" for checkout \"{$input->reference}\"",
                ProviderName::Monnify,
            );
        }
        $url = $data->text('checkoutUrl') ?? '';
        if ($url === '') {
            throw new VinPayException(ErrorCode::ProviderError, 'Monnify returned no payment link', ProviderName::Monnify);
        }

        return new Checkout($url, $reference, $data->id('transactionReference'));
    }

    public function verifyTransaction(string $reference): Transaction
    {
        try {
            $response = $this->withFreshToken(fn (): Payload => $this->http->get(
                '/api/v2/merchant/transactions/query',
                ['paymentReference' => $reference],
            ));
        } catch (VinPayException $error) {
            throw Errors::recode(
                $error,
                ErrorCode::NotFound,
                '/not found|could not find|does not exist|invalid (payment )?reference/i',
                [400, 422],
            );
        }

        return Mapping::transaction(self::expectBody($response, 'transaction query'), $response);
    }

    /** `monnify-signature` is the HMAC-SHA512 of the raw body, keyed with the secret key. */
    public function parseWebhook(string $rawBody, iterable $headers): WebhookEvent
    {
        $signature = Headers::get($headers, self::SIGNATURE_HEADER);
        if ($signature === null && !$this->allowUnsignedTestWebhooks) {
            throw new VinPayException(
                ErrorCode::InvalidSignature,
                $this->environment === Environment::Test
                    ? 'monnify-signature header is missing. Monnify does not sign sandbox webhooks: set '
                        . 'allow_unsigned_test_webhooks and confirm each payment with transactions->verify()'
                    : 'monnify-signature header is missing',
                ProviderName::Monnify,
            );
        }
        // A signature that is present is always checked.
        $expected = hash_hmac('sha512', $rawBody, $this->secretKey);
        if ($signature !== null && !hash_equals($expected, strtolower(trim($signature)))) {
            throw new VinPayException(
                ErrorCode::InvalidSignature,
                'monnify-signature does not match',
                ProviderName::Monnify,
            );
        }

        return Mapping::event(Webhook::decode($rawBody, ProviderName::Monnify), Webhook::digest($rawBody));
    }

    public function listBanks(): array
    {
        $response = $this->withFreshToken(fn (): Payload => $this->http->get('/api/v1/banks'));

        return Mapping::banks(self::expectBody($response, 'bank list'));
    }

    public function resolveAccount(string $accountNumber, string $bankCode): ResolvedAccount
    {
        try {
            $response = $this->withFreshToken(fn (): Payload => $this->http->get(
                '/api/v2/disbursements/account/validate',
                ['accountNumber' => $accountNumber, 'bankCode' => $bankCode],
            ));
        } catch (VinPayException $error) {
            throw Errors::recode(
                $error,
                ErrorCode::NotFound,
                '/invalid|could not|not found|unable to validate/i',
                [400, 422],
            );
        }
        $data = self::expectBody($response, 'account validation');

        return new ResolvedAccount($data->id('accountNumber') ?? '', $data->text('accountName') ?? '', $bankCode);
    }

    /**
     * Keeps the keys out of var_dump() and dd().
     *
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['name' => $this->name()->value, 'environment' => $this->environment->value];
    }

    /**
     * Repeats a call once with a new token when Monnify rejects a stored one (revoked or expired
     * early). A 401 means the call was not carried out, so this is safe for a POST too.
     *
     * @param Closure(): Payload $call
     */
    private function withFreshToken(Closure $call): Payload
    {
        $this->usedStoredToken = false;
        try {
            return $call();
        } catch (VinPayException $error) {
            // Read through a method: the call above changed it.
            if ($error->status !== 401 || !$this->usedStoredToken()) {
                throw $error;
            }
            $this->tokens->forget();

            return $call();
        }
    }

    private function usedStoredToken(): bool
    {
        return $this->usedStoredToken;
    }

    private function accessToken(): string
    {
        $stored = $this->tokens->get();
        $this->usedStoredToken = $stored !== null;

        return $stored ?? $this->login();
    }

    private function login(): string
    {
        $body = self::expectBody($this->authHttp->post('/api/v1/auth/login'), 'login');
        $token = $body->text('accessToken') ?? '';
        if ($token === '') {
            throw new VinPayException(
                ErrorCode::AuthFailed,
                'Monnify login returned no access token',
                ProviderName::Monnify,
            );
        }
        $lifetime = $body->value('expiresIn');
        $this->tokens->put($token, (is_numeric($lifetime) ? (int) $lifetime : 0) - self::TOKEN_MARGIN_SECONDS);

        return $token;
    }

    private static function expectBody(Payload $response, string $operation): Payload
    {
        if ($response->value('requestSuccessful') !== true || !is_array($response->value('responseBody'))) {
            throw new VinPayException(
                ErrorCode::ProviderError,
                "Monnify {$operation} failed: " . ($response->text('responseMessage') ?? 'no data returned'),
                ProviderName::Monnify,
            );
        }

        return $response->child('responseBody');
    }
}
