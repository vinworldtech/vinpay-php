<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Providers\Flutterwave;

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

final readonly class FlutterwaveProvider implements PaymentProvider
{
    // The same host serves test and live; the key decides which one a request lands in.
    public const BASE_URL = 'https://api.flutterwave.com';
    private const SIGNATURE_HEADER = 'verif-hash';

    private Environment $environment;
    private ?string $webhookSecretHash;
    private HttpClient $http;

    /**
     * @param string $secretKey The v3 secret key from Settings > API Keys: `FLWSECK_TEST-...` or `FLWSECK-...`.
     * @param string|null $webhookSecretHash The secret hash you chose under Settings > Webhooks. Webhooks
     *                                       are refused until it is set.
     */
    public function __construct(
        #[\SensitiveParameter] string $secretKey,
        #[\SensitiveParameter] ?string $webhookSecretHash = null,
        ?Environment $expectEnvironment = null,
        ?string $baseUrl = null,
        ?int $timeoutMs = null,
        ?HttpTransport $transport = null,
    ) {
        $this->environment = Environment::fromKey(ProviderName::Flutterwave, $secretKey);
        $this->environment->assertExpected(ProviderName::Flutterwave, $expectEnvironment);
        $this->webhookSecretHash = $webhookSecretHash === null ? null : trim($webhookSecretHash);
        if ($this->webhookSecretHash === '') {
            throw VinPayException::invalidInput(
                'The webhook secret hash must be the non-empty hash set under Settings > Webhooks',
            );
        }
        $secretKey = trim($secretKey);
        $this->http = new HttpClient(
            ProviderName::Flutterwave,
            $baseUrl ?? self::BASE_URL,
            static fn (): array => ['Authorization' => "Bearer {$secretKey}"],
            $transport,
            $timeoutMs,
        );
    }

    public function name(): ProviderName
    {
        return ProviderName::Flutterwave;
    }

    public function environment(): Environment
    {
        return $this->environment;
    }

    public function createCheckout(CheckoutInput $input): Checkout
    {
        $customer = ['email' => $input->customer->email];
        if ($input->customer->name !== null) {
            $customer['name'] = $input->customer->name;
        }
        if ($input->customer->phone !== null) {
            $customer['phonenumber'] = $input->customer->phone;
        }
        $body = [
            'tx_ref' => $input->reference,
            'amount' => JsonNumber::naira($input->amount, 'Flutterwave'),
            'currency' => $input->amount->currency->value,
            'redirect_url' => $input->callbackUrl,
            'customer' => $customer,
        ];
        if ($input->description !== null) {
            $body['customizations'] = ['description' => $input->description];
        }
        if ($input->metadata !== []) {
            $body['meta'] = (object) $input->metadata;
        }
        try {
            $response = $this->http->post('/v3/payments', $body);
        } catch (VinPayException $error) {
            throw Errors::recode(
                $error,
                ErrorCode::DuplicateReference,
                '/duplicate|already (been )?used|tx_ref.*(exist|used)/i',
            );
        }
        $link = self::expectData($response, 'payment link')->text('link') ?? '';
        if ($link === '') {
            throw new VinPayException(
                ErrorCode::ProviderError,
                'Flutterwave returned no payment link',
                ProviderName::Flutterwave,
            );
        }

        // Flutterwave creates its transaction id only once the payer starts paying.
        return new Checkout($link, $input->reference, null);
    }

    public function verifyTransaction(string $reference): Transaction
    {
        try {
            $response = $this->http->get('/v3/transactions/verify_by_reference', ['tx_ref' => $reference]);
        } catch (VinPayException $error) {
            throw Errors::recode($error, ErrorCode::NotFound, '/no transaction was found|not found/i', [400, 422]);
        }

        return Mapping::transaction(self::expectData($response, 'verify'), $response);
    }

    /** Flutterwave sends your secret hash back unchanged in `verif-hash`; there is no HMAC. */
    public function parseWebhook(string $rawBody, iterable $headers): WebhookEvent
    {
        if ($this->webhookSecretHash === null) {
            throw VinPayException::invalidInput(
                'Set the webhook secret hash (webhook_secret_hash) to verify Flutterwave webhooks: choose one '
                . 'under Settings > Webhooks and pass the same value here',
            );
        }
        $signature = Headers::get($headers, self::SIGNATURE_HEADER);
        if ($signature === null || !hash_equals($this->webhookSecretHash, $signature)) {
            throw new VinPayException(
                ErrorCode::InvalidSignature,
                'verif-hash is missing or does not match',
                ProviderName::Flutterwave,
            );
        }

        return Mapping::event(Webhook::decode($rawBody, ProviderName::Flutterwave), Webhook::digest($rawBody));
    }

    public function listBanks(): array
    {
        return Mapping::banks(self::expectData($this->http->get('/v3/banks/NG'), 'bank list'));
    }

    public function resolveAccount(string $accountNumber, string $bankCode): ResolvedAccount
    {
        try {
            $response = $this->http->post('/v3/accounts/resolve', [
                'account_number' => $accountNumber,
                'account_bank' => $bankCode,
            ]);
        } catch (VinPayException $error) {
            throw Errors::recode(
                $error,
                ErrorCode::NotFound,
                '/could not be validated|invalid account|not found|unable to resolve/i',
                [400, 422],
            );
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

    private static function expectData(Payload $response, string $operation): Payload
    {
        if ($response->value('status') !== 'success' || !is_array($response->value('data'))) {
            throw new VinPayException(
                ErrorCode::ProviderError,
                "Flutterwave {$operation} failed: " . ($response->text('message') ?? 'no data returned'),
                ProviderName::Flutterwave,
            );
        }

        return $response->child('data');
    }
}
