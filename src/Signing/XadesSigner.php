<?php

namespace Samples\Signing;

use DOMDocument;
use DOMElement;
use RuntimeException;
use SensitiveParameter;

/**
 * Enveloped XAdES-BES signature, as required by KSeF, the Polish national e-invoicing system,
 * when a company logs in with its certificate: exclusive C14N, SHA-256, RSA PKCS#1 v1.5 or
 * ECDSA with the signature value as R || S.
 */
class XadesSigner
{
    private const DS = 'http://www.w3.org/2000/09/xmldsig#';

    private const XADES = 'http://uri.etsi.org/01903/v1.3.2#';

    private const C14N = 'http://www.w3.org/2001/10/xml-exc-c14n#';

    private const SHA256 = 'http://www.w3.org/2001/04/xmlenc#sha256';

    public static function sign(string $xml, string $certificatePem, #[SensitiveParameter] string $privateKeyPem): string
    {
        $doc = new DOMDocument;
        $doc->preserveWhiteSpace = true;

        if (! $doc->loadXML($xml) || ! $doc->documentElement) {
            throw new RuntimeException('XAdES: invalid XML document.');
        }

        $key = openssl_pkey_get_private($privateKeyPem);
        $der = self::der($certificatePem);
        $parsed = openssl_x509_parse($certificatePem);

        if ($key === false || $parsed === false) {
            throw new RuntimeException('XAdES: cannot read the certificate or the private key.');
        }

        $details = openssl_pkey_get_details($key);
        $ec = ($details['type'] ?? null) === OPENSSL_KEYTYPE_EC;

        if (! $ec && ($details['type'] ?? null) !== OPENSSL_KEYTYPE_RSA) {
            throw new RuntimeException('XAdES: only RSA and EC keys are supported.');
        }

        // Digest of the document itself, before the signature is put inside it.
        $documentDigest = base64_encode(hash('sha256', $doc->documentElement->C14N(true, false), true));

        $signature = $doc->createElementNS(self::DS, 'ds:Signature');
        $signature->setAttribute('Id', 'Signature');
        $doc->documentElement->appendChild($signature);

        $signedInfo = self::el($doc, $signature, self::DS, 'ds:SignedInfo');
        self::el($doc, $signedInfo, self::DS, 'ds:CanonicalizationMethod')->setAttribute('Algorithm', self::C14N);
        self::el($doc, $signedInfo, self::DS, 'ds:SignatureMethod')->setAttribute('Algorithm', $ec
            ? 'http://www.w3.org/2001/04/xmldsig-more#ecdsa-sha256'
            : 'http://www.w3.org/2001/04/xmldsig-more#rsa-sha256');

        $rootReference = self::el($doc, $signedInfo, self::DS, 'ds:Reference');
        $rootReference->setAttribute('URI', '');
        $transforms = self::el($doc, $rootReference, self::DS, 'ds:Transforms');
        self::el($doc, $transforms, self::DS, 'ds:Transform')->setAttribute('Algorithm', 'http://www.w3.org/2000/09/xmldsig#enveloped-signature');
        self::el($doc, $transforms, self::DS, 'ds:Transform')->setAttribute('Algorithm', self::C14N);
        self::el($doc, $rootReference, self::DS, 'ds:DigestMethod')->setAttribute('Algorithm', self::SHA256);
        self::el($doc, $rootReference, self::DS, 'ds:DigestValue', $documentDigest);

        $propertiesReference = self::el($doc, $signedInfo, self::DS, 'ds:Reference');
        $propertiesReference->setAttribute('URI', '#SignedProperties');
        $propertiesReference->setAttribute('Type', 'http://uri.etsi.org/01903#SignedProperties');
        $transforms = self::el($doc, $propertiesReference, self::DS, 'ds:Transforms');
        self::el($doc, $transforms, self::DS, 'ds:Transform')->setAttribute('Algorithm', self::C14N);
        self::el($doc, $propertiesReference, self::DS, 'ds:DigestMethod')->setAttribute('Algorithm', self::SHA256);
        $propertiesDigest = self::el($doc, $propertiesReference, self::DS, 'ds:DigestValue', '');

        $signatureValue = self::el($doc, $signature, self::DS, 'ds:SignatureValue', '');

        $keyInfo = self::el($doc, $signature, self::DS, 'ds:KeyInfo');
        $x509 = self::el($doc, $keyInfo, self::DS, 'ds:X509Data');
        self::el($doc, $x509, self::DS, 'ds:X509Certificate', base64_encode($der));

        $object = self::el($doc, $signature, self::DS, 'ds:Object');
        $qualifying = self::el($doc, $object, self::XADES, 'xades:QualifyingProperties');
        $qualifying->setAttribute('Target', '#Signature');
        $signedProperties = self::el($doc, $qualifying, self::XADES, 'xades:SignedProperties');
        $signedProperties->setAttribute('Id', 'SignedProperties');
        $signatureProperties = self::el($doc, $signedProperties, self::XADES, 'xades:SignedSignatureProperties');
        // A minute back, as the reference client does: the clocks of the two sides differ.
        self::el($doc, $signatureProperties, self::XADES, 'xades:SigningTime', gmdate('Y-m-d\TH:i:s\Z', time() - 60));
        $signingCertificate = self::el($doc, $signatureProperties, self::XADES, 'xades:SigningCertificate');
        $cert = self::el($doc, $signingCertificate, self::XADES, 'xades:Cert');
        $certDigest = self::el($doc, $cert, self::XADES, 'xades:CertDigest');
        self::el($doc, $certDigest, self::DS, 'ds:DigestMethod')->setAttribute('Algorithm', self::SHA256);
        self::el($doc, $certDigest, self::DS, 'ds:DigestValue', base64_encode(hash('sha256', $der, true)));
        $issuerSerial = self::el($doc, $cert, self::XADES, 'xades:IssuerSerial');
        self::el($doc, $issuerSerial, self::DS, 'ds:X509IssuerName', self::issuerName((array) ($parsed['issuer'] ?? [])));
        self::el($doc, $issuerSerial, self::DS, 'ds:X509SerialNumber', self::serialDecimal($parsed));

        $propertiesDigest->nodeValue = base64_encode(hash('sha256', $signedProperties->C14N(true, false), true));

        if (! openssl_sign($signedInfo->C14N(true, false), $raw, $key, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('XAdES: signing failed.');
        }

        $signatureValue->nodeValue = base64_encode($ec ? self::ecdsaDerToRaw($raw, (int) ceil(($details['bits'] ?? 256) / 8)) : $raw);

        return $doc->saveXML();
    }

    /** ASN.1 DER SEQUENCE(INTEGER r, INTEGER s) to the fixed-width R || S of XML Signature. */
    public static function ecdsaDerToRaw(string $der, int $size): string
    {
        $offset = 0;

        $read = function () use ($der, &$offset): int {
            $length = ord($der[$offset++]);

            if ($length & 0x80) {
                $bytes = $length & 0x7F;
                $length = 0;

                for ($i = 0; $i < $bytes; $i++) {
                    $length = ($length << 8) | ord($der[$offset++]);
                }
            }

            return $length;
        };

        if (ord($der[$offset++]) !== 0x30) {
            throw new RuntimeException('XAdES: unexpected ECDSA signature format.');
        }

        $read();
        $parts = [];

        for ($i = 0; $i < 2; $i++) {
            if (ord($der[$offset++]) !== 0x02) {
                throw new RuntimeException('XAdES: unexpected ECDSA signature format.');
            }

            $length = $read();
            $parts[] = str_pad(ltrim(substr($der, $offset, $length), "\x00"), $size, "\x00", STR_PAD_LEFT);
            $offset += $length;
        }

        return $parts[0].$parts[1];
    }

    public static function der(string $pem): string
    {
        if (! preg_match('/-----BEGIN CERTIFICATE-----(.+?)-----END CERTIFICATE-----/s', $pem, $m)) {
            throw new RuntimeException('XAdES: the certificate is not in PEM format.');
        }

        return (string) base64_decode(preg_replace('/\s+/', '', $m[1]), true);
    }

    /** Most specific attribute first, like .NET's X509Certificate2.Issuer the reference client sends. */
    private static function issuerName(array $issuer): string
    {
        $short = ['commonName' => 'CN', 'organizationName' => 'O', 'organizationalUnitName' => 'OU', 'countryName' => 'C',
            'localityName' => 'L', 'stateOrProvinceName' => 'S', 'serialNumber' => 'SERIALNUMBER',
            'organizationIdentifier' => 'OID.2.5.4.97', 'emailAddress' => 'E'];
        $parts = [];

        foreach ($issuer as $name => $values) {
            foreach ((array) $values as $value) {
                $value = (string) $value;
                $parts[] = ($short[$name] ?? $name).'='.(preg_match('/[,+"\\\\<>;]/', $value) ? '"'.str_replace('"', '""', $value).'"' : $value);
            }
        }

        return implode(', ', array_reverse($parts));
    }

    private static function serialDecimal(array $parsed): string
    {
        if (isset($parsed['serialNumber']) && ctype_digit((string) $parsed['serialNumber'])) {
            return (string) $parsed['serialNumber'];
        }

        $hex = ltrim((string) ($parsed['serialNumberHex'] ?? '0'), '0') ?: '0';
        $decimal = '0';

        // Base conversion by hand: serial numbers are longer than PHP integers.
        foreach (str_split($hex) as $digit) {
            $carry = hexdec($digit);
            $out = '';

            for ($i = strlen($decimal) - 1; $i >= 0; $i--) {
                $value = ((int) $decimal[$i]) * 16 + $carry;
                $out = ($value % 10).$out;
                $carry = intdiv($value, 10);
            }

            $decimal = ltrim(($carry > 0 ? $carry : '').$out, '0') ?: '0';
        }

        return $decimal;
    }

    private static function el(DOMDocument $doc, DOMElement $parent, string $ns, string $name, ?string $value = null): DOMElement
    {
        $element = $doc->createElementNS($ns, $name);

        if ($value !== null) {
            $element->appendChild($doc->createTextNode($value));
        }

        $parent->appendChild($element);

        return $element;
    }
}
