<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Testing;

use DateTimeImmutable;
use DateTimeZone;
use VinWorld\VinPay\Data\Bank;
use VinWorld\VinPay\Data\Checkout;
use VinWorld\VinPay\Data\CheckoutInput;
use VinWorld\VinPay\Data\EventType;
use VinWorld\VinPay\Data\Payer;
use VinWorld\VinPay\Data\ResolvedAccount;
use VinWorld\VinPay\Data\Transaction;
use VinWorld\VinPay\Data\TransactionStatus;
use VinWorld\VinPay\Data\WebhookEvent;
use VinWorld\VinPay\Environment;
use VinWorld\VinPay\ErrorCode;
use VinWorld\VinPay\Internal\Dates;
use VinWorld\VinPay\Internal\Headers;
use VinWorld\VinPay\Internal\Json;
use VinWorld\VinPay\Internal\Webhook;
use VinWorld\VinPay\Money;
use VinWorld\VinPay\PaymentProvider;
use VinWorld\VinPay\ProviderName;
use VinWorld\VinPay\VinPayException;

/** An in-memory provider for tests and local development. It never makes a network call. */
final class FakeProvider implements PaymentProvider
{
    public const SIGNATURE_HEADER = 'x-vinpay-fake-signature';

    /** @var array<string, Transaction> */
    private array $transactions = [];
    /** @var list<Bank> */
    private readonly array $banks;

    /**
     * @param array<string, string> $accounts Accounts `resolveAccount` knows, keyed
     *                                        "<bankCode>:<accountNumber>", valued by account name.
     * @param list<Bank>|null $banks
     */
    public function __construct(
        private readonly array $accounts = [],
        ?array $banks = null,
        private readonly Environment $environment = Environment::Test,
        private readonly string $webhookSecret = 'vinpay-fake-webhook-secret',
    ) {
        $this->banks = $banks ?? [
            new Bank('044', 'Access Bank'),
            new Bank('058', 'Guaranty Trust Bank'),
            new Bank('057', 'Zenith Bank'),
        ];
    }

    public function name(): ProviderName
    {
        return ProviderName::Fake;
    }

    public function environment(): Environment
    {
        return $this->environment;
    }

    public function createCheckout(CheckoutInput $input): Checkout
    {
        if (isset($this->transactions[$input->reference])) {
            throw $this->error(ErrorCode::DuplicateReference, "Reference \"{$input->reference}\" was already used");
        }
        $providerReference = 'fake_' . (count($this->transactions) + 1);
        $this->transactions[$input->reference] = new Transaction(
            reference: $input->reference,
            providerReference: $providerReference,
            provider: ProviderName::Fake,
            status: TransactionStatus::Pending,
            amount: $input->amount,
            fees: null,
            channel: null,
            paidAt: null,
            customer: new Payer($input->customer->email, $input->customer->name),
            metadata: $input->metadata,
            failureReason: null,
            raw: ['input' => $input],
        );

        return new Checkout(
            'https://checkout.fake.vinpay.invalid/' . rawurlencode($input->reference),
            $input->reference,
            $providerReference,
        );
    }

    public function verifyTransaction(string $reference): Transaction
    {
        return $this->transactions[$reference]
            ?? throw $this->error(ErrorCode::NotFound, "No transaction with reference \"{$reference}\"");
    }

    /** Settles a payment, as the payer finishing checkout would. `$paidAmount` simulates a short payment. */
    public function complete(
        string $reference,
        TransactionStatus $outcome = TransactionStatus::Succeeded,
        ?Money $paidAmount = null,
    ): Transaction {
        $current = $this->verifyTransaction($reference);
        $succeeded = $outcome === TransactionStatus::Succeeded;

        return $this->transactions[$reference] = new Transaction(
            reference: $current->reference,
            providerReference: $current->providerReference,
            provider: $current->provider,
            status: $outcome,
            amount: $paidAmount ?? $current->amount,
            fees: null,
            channel: $succeeded ? 'card' : null,
            paidAt: $succeeded ? self::now() : null,
            customer: $current->customer,
            metadata: $current->metadata,
            failureReason: $succeeded ? null : $outcome->value,
            raw: $current->raw,
        );
    }

    /** A webhook body and headers signed the way `parseWebhook` expects. */
    public function webhookFor(string $reference): SignedWebhook
    {
        $transaction = $this->verifyTransaction($reference);
        $body = Json::encode([
            'id' => 'evt_' . ($transaction->providerReference ?? $reference),
            'type' => ($transaction->succeeded() ? EventType::PaymentSucceeded : EventType::PaymentFailed)->value,
            'reference' => $reference,
            'occurredAt' => self::now()->format('Y-m-d\TH:i:s.v\Z'),
        ]);

        return new SignedWebhook($body, [self::SIGNATURE_HEADER => hash_hmac('sha512', $body, $this->webhookSecret)]);
    }

    public function parseWebhook(string $rawBody, iterable $headers): WebhookEvent
    {
        $signature = Headers::get($headers, self::SIGNATURE_HEADER);
        if ($signature === null || !hash_equals(hash_hmac('sha512', $rawBody, $this->webhookSecret), $signature)) {
            throw $this->error(ErrorCode::InvalidSignature, 'Webhook signature does not match');
        }
        $body = Webhook::decode($rawBody, ProviderName::Fake);

        return new WebhookEvent(
            id: $body->id('id') ?? Webhook::digest($rawBody),
            type: EventType::tryFrom($body->text('type') ?? '') ?? EventType::Unknown,
            reference: $body->text('reference'),
            provider: ProviderName::Fake,
            occurredAt: Dates::iso($body->text('occurredAt')),
            raw: $body->data,
        );
    }

    public function listBanks(): array
    {
        return $this->banks;
    }

    public function resolveAccount(string $accountNumber, string $bankCode): ResolvedAccount
    {
        $name = $this->accounts["{$bankCode}:{$accountNumber}"]
            ?? throw $this->error(ErrorCode::NotFound, 'Account not found');

        return new ResolvedAccount($accountNumber, $name, $bankCode);
    }

    private function error(ErrorCode $code, string $message): VinPayException
    {
        return new VinPayException($code, $message, ProviderName::Fake);
    }

    private static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
}
