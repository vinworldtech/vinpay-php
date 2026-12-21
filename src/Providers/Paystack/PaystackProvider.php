<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Providers\Paystack;

use Closure;
use VinWorld\VinPay\Data\Bank;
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
use VinWorld\VinPay\Internal\Payload;
use VinWorld\VinPay\Internal\Webhook;
use VinWorld\VinPay\PaymentProvider;
use VinWorld\VinPay\ProviderName;
use VinWorld\VinPay\VinPayException;

final readonly class PaystackProvider implements PaymentProvider
{
    public const BASE_URL = 'https://api.paystack.co';
    // Paystack caps perPage at 100; a few pages cover every Nigerian bank and MFB.
    private const BANK_PAGE_SIZE = 100;
    private const MAX_BANK_PAGES = 20;
    private const WEBHOOK_SECRET_PREFIX = 'whsec_';

    private Environment $environment;
    private string $apiKey;
    /** @var list<string> */
    private array $webhookSecrets;
    private HttpClient $http;

    /**
     * @param string $apiKey A restricted key (`rk_test_...` / `rk_live_...`), or an older all-access
     *                       secret key (`sk_test_...` / `sk_live_...`).
     * @param string|list<string>|null $webhookSecret The webhook signing secret (`whsec_...`). Needed to
     *                                                receive webhooks with a restricted key. Pass two
     *                                                during a rotation overlap.
     * @param (Closure(): int)|null $now Current Unix time, for the webhook replay window. Only tests need this.
     */
    public function __construct(
        #[\SensitiveParameter] string $apiKey,
        #[\SensitiveParameter] string|array|null $webhookSecret = null,
        ?Environment $expectEnvironment = null,
        ?string $baseUrl = null,
        ?int $timeoutMs = null,
        ?HttpTransport $transport = null,
        private ?Closure $now = null,
    ) {
        $this->environment = Environment::fromKey(ProviderName::Paystack, $apiKey);
        $this->environment->assertExpected(ProviderName::Paystack, $expectEnvironment);
        $this->apiKey = $apiKey = trim($apiKey);
        $this->webhookSecrets = self::readWebhookSecrets($webhookSecret);
        $this->http = new HttpClient(
            ProviderName::Paystack,
            $baseUrl ?? self::BASE_URL,
            static fn (): array => ['Authorization' => "Bearer {$apiKey}"],
            $transport,
            $timeoutMs,
        );
    }

    public function name(): ProviderName
    {
        return ProviderName::Paystack;
    }

    public function environment(): Environment
    {
        return $this->environment;
    }

    public function createCheckout(CheckoutInput $input): Checkout
    {
        $metadata = $input->metadata;
        if ($input->customer->name !== null) {
            $metadata['customer_name'] = $input->customer->name;
        }
        if ($input->description !== null) {
            $metadata['description'] = $input->description;
        }
        try {
            $response = $this->http->post('/transaction/initialize', [
                'email' => $input->customer->email,
                // Sent as a string of kobo, which Paystack accepts.
                'amount' => (string) $input->amount->minor,
                'currency' => $input->amount->currency->value,
                'reference' => $input->reference,
                'callback_url' => $input->callbackUrl,
                'metadata' => (object) $metadata,
            ]);
        } catch (VinPayException $error) {
            // Paystack answers a reused reference with a 400 "Duplicate Transaction Reference".
            throw Errors::recode($error, ErrorCode::DuplicateReference, '/duplicate/i', [400]);
        }
        $data = self::expectData($response, 'initialize');
        $url = $data->text('authorization_url') ?? '';
        if ($url === '') {
            throw new VinPayException(ErrorCode::ProviderError, 'Paystack returned no payment link', ProviderName::Paystack);
        }

        return new Checkout($url, $data->id('reference') ?? $input->reference, $data->text('access_code'));
    }

    public function verifyTransaction(string $reference): Transaction
    {
        try {
            $response = $this->http->get('/transaction/verify/' . rawurlencode($reference));
        } catch (VinPayException $error) {
            throw Errors::recode($error, ErrorCode::NotFound, '/reference not found|transaction not found/i', [400]);
        }

        return Mapping::transaction(self::expectData($response, 'verify'), $response);
    }

    public function parseWebhook(string $rawBody, iterable $headers): WebhookEvent
    {
        $this->verifyWebhook($rawBody, $headers);

        return Mapping::event(Webhook::decode($rawBody, ProviderName::Paystack), Webhook::digest($rawBody));
    }

    public function listBanks(): array
    {
        $banks = [];
        $cursor = null;
        for ($page = 0; $page < self::MAX_BANK_PAGES; $page++) {
            $response = $this->http->get('/bank', [
                'country' => 'nigeria',
                'currency' => 'NGN',
                'perPage' => self::BANK_PAGE_SIZE,
                'use_cursor' => 'true',
                'next' => $cursor,
            ]);
            foreach (self::expectData($response, 'bank list')->rows() as $bank) {
                if ($bank->value('active') !== false && $bank->value('is_deleted') !== true) {
                    $banks[] = new Bank($bank->id('code') ?? '', $bank->text('name') ?? '');
                }
            }
            $cursor = $response->child('meta')->text('next');
            if ($cursor === null || $cursor === '') {
                return $banks;
            }
        }
        throw new VinPayException(
            ErrorCode::ProviderError,
            'Paystack bank list did not end after ' . self::MAX_BANK_PAGES . ' pages',
            ProviderName::Paystack,
        );
    }

    public function resolveAccount(string $accountNumber, string $bankCode): ResolvedAccount
    {
        try {
            $response = $this->http->get('/bank/resolve', [
                'account_number' => $accountNumber,
                'bank_code' => $bankCode,
            ]);
        } catch (VinPayException $error) {
            throw Errors::recode($error, ErrorCode::NotFound, '/could not resolve|invalid account|unknown bank/i', [400, 422]);
        }
        $data = self::expectData($response, 'account resolve');

        return new ResolvedAccount($data->id('account_number') ?? '', $data->text('account_name') ?? '', $bankCode);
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
     * With a signing secret configured, only `Paystack-Signature` is accepted. Without one, the
     * older `x-paystack-signature` check works only for an sk_ secret key: restricted keys
     * cannot verify webhooks.
     *
     * @param iterable<mixed, mixed> $headers
     */
    private function verifyWebhook(string $rawBody, iterable $headers): void
    {
        if ($this->webhookSecrets !== []) {
            $header = Headers::get($headers, Signature::HEADER) ?? throw self::signatureError(
                'Paystack-Signature header is missing. If your events do not carry it yet, the signing '
                . 'secret for this mode is not active on the dashboard',
            );
            $now = $this->now === null ? time() : ($this->now)();
            if (!Signature::matches($rawBody, $header, $this->webhookSecrets, $now)) {
                throw self::signatureError('Paystack-Signature does not match, or is outside the 300-second window');
            }

            return;
        }
        if (!str_starts_with($this->apiKey, 'sk_')) {
            throw VinPayException::invalidInput(
                'Set the webhook secret (whsec_...) to verify Paystack webhooks: restricted keys cannot '
                . 'check webhook signatures. Find it under Developers > API configuration',
            );
        }
        $legacy = Headers::get($headers, Signature::LEGACY_HEADER);
        if ($legacy === null || !Signature::matchesLegacy($rawBody, $legacy, $this->apiKey)) {
            throw self::signatureError('x-paystack-signature does not match');
        }
    }

    /**
     * @param string|array<array-key, mixed>|null $value
     * @return list<string>
     */
    private static function readWebhookSecrets(#[\SensitiveParameter] string|array|null $value): array
    {
        if ($value === null) {
            return [];
        }
        $secrets = [];
        foreach ((array) $value as $secret) {
            $secret = is_string($secret) ? trim($secret) : '';
            // The prefix alone is not a secret.
            if (!str_starts_with($secret, self::WEBHOOK_SECRET_PREFIX) || $secret === self::WEBHOOK_SECRET_PREFIX) {
                $secrets = [];
                break;
            }
            $secrets[] = $secret;
        }

        return $secrets !== [] ? $secrets : throw VinPayException::invalidInput(
            'The webhook secret must be a Paystack signing secret starting with "' . self::WEBHOOK_SECRET_PREFIX . '"',
        );
    }

    private static function signatureError(string $message): VinPayException
    {
        return new VinPayException(ErrorCode::InvalidSignature, $message, ProviderName::Paystack);
    }

    private static function expectData(Payload $response, string $operation): Payload
    {
        if ($response->value('status') !== true || !is_array($response->value('data'))) {
            throw new VinPayException(
                ErrorCode::ProviderError,
                "Paystack {$operation} failed: " . ($response->text('message') ?? 'no data returned'),
                ProviderName::Paystack,
            );
        }

        return $response->child('data');
    }
}
