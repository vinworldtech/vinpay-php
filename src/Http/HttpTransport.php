<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Http;

/** Sends one request. Replace it to route through a proxy, or to script responses in tests. */
interface HttpTransport
{
    /** @throws TransportException When no response arrived (network error or timeout). */
    public function send(HttpRequest $request): HttpResponse;
}
