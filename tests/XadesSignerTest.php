<?php

namespace Samples\Tests;

use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Samples\Signing\XadesSigner;

class XadesSignerTest extends TestCase
{
    #[DataProvider('keys')]
    public function test_the_signature_and_both_digests_verify(array $options, bool $ec): void
    {
        // Own config file: PHP on Windows often cannot find the system one, and no key is made without it.
        $options += ['config' => __DIR__.'/openssl.cnf', 'digest_alg' => 'sha256'];

        $key = openssl_pkey_new($options);
        $certificate = openssl_csr_sign(openssl_csr_new(['commonName' => 'Test'], $key, $options), null, $key, 1, $options);
        openssl_pkey_export($key, $keyPem, null, $options);
        openssl_x509_export($certificate, $certificatePem);

        $xml = '<Request xmlns="urn:test"><Challenge>abc</Challenge></Request>';
        $doc = new DOMDocument;
        $doc->loadXML(XadesSigner::sign($xml, $certificatePem, $keyPem));

        $xpath = new DOMXPath($doc);
        $xpath->registerNamespace('ds', 'http://www.w3.org/2000/09/xmldsig#');
        $xpath->registerNamespace('xades', 'http://uri.etsi.org/01903/v1.3.2#');

        $signedInfo = $xpath->query('//ds:SignedInfo')->item(0)->C14N(true, false);
        $signature = base64_decode($xpath->evaluate('string(//ds:SignatureValue)'));

        if ($ec) {
            $this->assertSame(64, strlen($signature));
            $signature = self::rawToDer($signature);
        }

        $this->assertSame(1, openssl_verify($signedInfo, $signature, $certificatePem, OPENSSL_ALGO_SHA256));

        $properties = $xpath->query('//xades:SignedProperties')->item(0)->C14N(true, false);
        $this->assertSame(
            base64_encode(hash('sha256', $properties, true)),
            $xpath->evaluate('string(//ds:Reference[@URI="#SignedProperties"]/ds:DigestValue)'),
        );

        // The enveloped-signature transform: the document digest is taken without the signature.
        $node = $xpath->query('//ds:Signature')->item(0);
        $expected = $xpath->evaluate('string(//ds:Reference[@URI=""]/ds:DigestValue)');
        $node->parentNode->removeChild($node);
        $this->assertSame(base64_encode(hash('sha256', $doc->documentElement->C14N(true, false), true)), $expected);
    }

    public static function keys(): array
    {
        return [
            'RSA' => [['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048], false],
            'EC P-256' => [['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'], true],
        ];
    }

    private static function rawToDer(string $raw): string
    {
        $der = '';

        foreach (str_split($raw, 32) as $number) {
            $number = ltrim($number, "\x00");
            $number = ord($number[0]) & 0x80 ? "\x00".$number : $number;
            $der .= "\x02".chr(strlen($number)).$number;
        }

        return "\x30".chr(strlen($der)).$der;
    }
}
