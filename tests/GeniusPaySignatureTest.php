<?php

declare(strict_types=1);

require_once __DIR__ . '/../services/GeniusPayClient.php';

$secret = 'whsec_test';
$body = '{"event_type":"transaction.completed","transaction_ref":"R261214ABC"}';
$timestamp = (string) time();
$signature = hash_hmac('sha256', $timestamp . '.' . $body, $secret);
$header = 't=' . $timestamp . ',v1=' . $signature;

$valid = GeniusPayClient::verifySignature($body, $header, $timestamp, $secret);
$tampered = GeniusPayClient::verifySignature($body . ' ', $header, $timestamp, $secret);
$old = GeniusPayClient::verifySignature($body, 't=100,v1=' . hash_hmac('sha256', '100.' . $body, $secret), '100', $secret, time());
$mismatch = GeniusPayClient::verifySignature($body, $header, (string) ((int) $timestamp + 1), $secret);

if (!$valid || $tampered || $old || $mismatch) {
    fwrite(STDERR, "Signature GeniusPay : échec\n");
    exit(1);
}

fwrite(STDOUT, "Signature GeniusPay : ok\n");
