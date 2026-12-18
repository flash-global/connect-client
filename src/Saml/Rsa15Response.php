<?php

namespace Fei\Service\Connect\Client\Saml;

use DOMNode;
use LightSaml\Context\Model\DeserializationContext;
use LightSaml\Model\Assertion\Assertion;
use LightSaml\Model\Protocol\Response;
use LightSaml\Model\Protocol\StatusResponse;
use LightSaml\SamlConstants;

/**
 * Class Rsa15Response
 *
 * Saml Response whose encrypted assertions are read by Rsa15EncryptedAssertionReader.
 *
 * @package Fei\Service\Connect\Client\Saml
 */
class Rsa15Response extends Response
{
    /**
     * Same as Response::deserialize() except for the class reading the encrypted assertions
     *
     * {@inheritdoc}
     */
    public function deserialize(DOMNode $node, DeserializationContext $context): void
    {
        $this->checkXmlNodeName($node, 'Response', SamlConstants::NS_PROTOCOL);

        StatusResponse::deserialize($node, $context);

        $this->assertions = [];
        $this->manyElementsFromXml(
            $node,
            $context,
            'Assertion',
            'saml',
            Assertion::class,
            'addAssertion'
        );

        $this->encryptedAssertions = [];
        $this->manyElementsFromXml(
            $node,
            $context,
            'EncryptedAssertion',
            'saml',
            Rsa15EncryptedAssertionReader::class,
            'addEncryptedAssertion'
        );
    }
}
