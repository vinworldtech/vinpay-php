<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Http;

final class CurlTransport implements HttpTransport
{
    public function send(#[\SensitiveParameter] HttpRequest $request): HttpResponse
    {
        // An empty "Expect" stops curl waiting for a 100-continue before sending the body.
        $headers = ['Expect:'];
        foreach ($request->headers as $name => $value) {
            $headers[] = "{$name}: {$value}";
        }
        $options = [
            CURLOPT_URL => $request->url,
            CURLOPT_CUSTOMREQUEST => $request->method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_TIMEOUT_MS => $request->timeoutMs,
            CURLOPT_CONNECTTIMEOUT_MS => $request->timeoutMs,
            CURLOPT_NOSIGNAL => true,
        ];
        if ($request->method !== 'GET') {
            // Set even without a body, so that Content-Length: 0 is sent.
            $options[CURLOPT_POSTFIELDS] = $request->body ?? '';
            if ($request->body === null) {
                // Otherwise curl labels the empty body as a form post.
                $headers[] = 'Content-Type:';
            }
        }
        $options[CURLOPT_HTTPHEADER] = $headers;

        $handle = curl_init();
        curl_setopt_array($handle, $options);
        $body = curl_exec($handle);
        if (!is_string($body)) {
            throw new TransportException(
                curl_errno($handle) === CURLE_OPERATION_TIMEDOUT ? 'request timed out' : curl_error($handle),
                curl_errno($handle),
            );
        }

        return new HttpResponse(curl_getinfo($handle, CURLINFO_RESPONSE_CODE), $body);
    }
}
