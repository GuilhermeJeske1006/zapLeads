<?php

namespace App\Services\WhiteLabel;

use App\Services\WhiteLabel\Contracts\CertificateProbe;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/** TLS handshake only, nothing is sent. PHP verifies the chain, the name and the validity dates. */
class StreamCertificateProbe implements CertificateProbe
{
    private const TIMEOUT_SECONDS = 8;

    public function validCertificateExpiry(string $hostname): ?CarbonInterface
    {
        $context = stream_context_create(['ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'peer_name' => $hostname,
            'capture_peer_cert' => true,
        ]]);

        $socket = @stream_socket_client("ssl://{$hostname}:443", $errno, $error, self::TIMEOUT_SECONDS, STREAM_CLIENT_CONNECT, $context);
        if ($socket === false) {
            return null;
        }

        $certificate = stream_context_get_params($socket)['options']['ssl']['peer_certificate'] ?? null;
        fclose($socket);
        $expires = $certificate ? (openssl_x509_parse($certificate)['validTo_time_t'] ?? null) : null;

        return $expires ? CarbonImmutable::createFromTimestamp($expires) : null;
    }
}
