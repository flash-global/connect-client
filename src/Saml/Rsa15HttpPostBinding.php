<?php

namespace Fei\Service\Connect\Client\Saml;

use DOMComment;
use LightSaml\Binding\HttpPostBinding;
use LightSaml\Context\Profile\MessageContext;
use LightSaml\Model\Protocol\SamlMessage;
use LightSaml\SamlConstants;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Class Rsa15HttpPostBinding
 *
 * HTTP POST binding which reads a Saml Response as a Rsa15Response. Any other message is read by litesaml.
 *
 * @package Fei\Service\Connect\Client\Saml
 */
class Rsa15HttpPostBinding extends HttpPostBinding
{
    /**
     * {@inheritdoc}
     */
    public function receive(ServerRequestInterface $request, MessageContext $context): SamlMessage
    {
        $post = (array) ($request->getParsedBody() ?? []);

        if (array_key_exists('SAMLRequest', $post)
            || !array_key_exists('SAMLResponse', $post)
            || !is_string($post['SAMLResponse'])
        ) {
            return parent::receive($request, $context);
        }

        // Same decoding as HttpPostBinding::receive()
        $xml = base64_decode($post['SAMLResponse'], true);
        if (false !== $xml && false !== ($inflated = @gzinflate($xml))) {
            $xml = $inflated;
        }

        $deserializationContext = $context->getDeserializationContext();

        if (!is_string($xml) || '' === $xml || !@$deserializationContext->getDocument()->loadXML($xml)) {
            return parent::receive($request, $context);
        }

        // Same root element lookup as SamlMessage::fromXML()
        $node = $deserializationContext->getDocument()->firstChild;
        while ($node && $node instanceof DOMComment) {
            $node = $node->nextSibling;
        }

        if (!$node || SamlConstants::NS_PROTOCOL !== $node->namespaceURI || 'Response' !== $node->localName) {
            return parent::receive($request, $context);
        }

        $response = new Rsa15Response();
        $response->deserialize($node, $deserializationContext);

        if (array_key_exists('RelayState', $post)) {
            $response->setRelayState($post['RelayState']);
        }

        $context->setMessage($response);

        return $response;
    }
}
