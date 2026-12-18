<?php

namespace Fei\Service\Connect\Client\Saml;

use LightSaml\Model\Assertion\EncryptedAssertionReader;
use RobRichards\XMLSecLibs\XMLSecurityKey;

/**
 * Class Rsa15EncryptedAssertionReader
 *
 * EncryptedAssertion reader which still accepts the RSA 1.5 key transport, as lightsaml 1.x did.
 *
 * The Identity Provider encrypts the assertion key with RSA 1.5 (lightsaml 1.x default). litesaml 6 and
 * xmlseclibs 5 refuse this algorithm unless it is explicitly allowed (Bleichenbacher risk). This class can be
 * removed once the Identity Provider encrypts with RSA-OAEP.
 *
 * @package Fei\Service\Connect\Client\Saml
 */
class Rsa15EncryptedAssertionReader extends EncryptedAssertionReader
{
    /**
     * Key transport algorithms accepted when decrypting: the litesaml ones plus RSA 1.5
     */
    public const ALLOWED_KEY_ALGORITHMS = [
        XMLSecurityKey::RSA_OAEP_MGF1P,
        XMLSecurityKey::RSA_OAEP,
        XMLSecurityKey::RSA_1_5,
    ];

    /**
     * {@inheritdoc}
     */
    protected function loadSymmetricKeyInfo(XMLSecurityKey $symmetricKey): XMLSecurityKey
    {
        $this->xmlEnc->allowRSA15KeyTransport = true;

        return parent::loadSymmetricKeyInfo($symmetricKey);
    }
}
