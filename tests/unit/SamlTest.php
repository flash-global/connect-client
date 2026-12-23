<?php

namespace Test\Fei\Service\Connect\Client;

use Fei\Service\Connect\Client\Exception\SamlException;
use Fei\Service\Connect\Client\Metadata;
use Fei\Service\Connect\Client\MetadataBuilder;
use Fei\Service\Connect\Client\Saml;
use Fei\Service\Connect\Common\Cryptography\RsaKeyGen;
use Fei\Service\Connect\Common\Cryptography\X509CertificateGen;
use Fei\Service\Connect\Common\Entity\User;
use LightSaml\ClaimTypes;
use LightSaml\Context\Model\SerializationContext;
use LightSaml\Credential\KeyHelper;
use LightSaml\Credential\X509Certificate;
use LightSaml\Model\Assertion\Assertion;
use LightSaml\Model\Assertion\Attribute;
use LightSaml\Model\Assertion\AttributeStatement;
use LightSaml\Model\Assertion\AuthnStatement;
use LightSaml\Model\Assertion\EncryptedAssertionWriter;
use LightSaml\Model\Assertion\Issuer;
use LightSaml\Model\Assertion\NameID;
use LightSaml\Model\Metadata\EntityDescriptor;
use LightSaml\Model\Metadata\IdpSsoDescriptor;
use LightSaml\Model\Metadata\KeyDescriptor;
use LightSaml\Model\Metadata\SingleLogoutService;
use LightSaml\Model\Metadata\SingleSignOnService;
use LightSaml\Model\Protocol\LogoutRequest;
use LightSaml\Model\Protocol\Response;
use LightSaml\Model\Protocol\Status;
use LightSaml\Model\Protocol\StatusCode;
use LightSaml\Model\XmlDSig\SignatureWriter;
use LightSaml\SamlConstants;
use PHPUnit\Framework\TestCase;
use RobRichards\XMLSecLibs\XMLSecurityDSig;
use RobRichards\XMLSecLibs\XMLSecurityKey;

/**
 * Class SamlTest
 *
 * Exchanges with an Identity Provider which behaves like the one built on lightsaml 1.x: RSA-SHA1 signatures and
 * assertions encrypted with AES128-CBC and the RSA 1.5 key transport.
 *
 * @package Test\Fei\Service\Connect\Client
 */
class SamlTest extends TestCase
{
    const SP = 'http://sp.test';
    const IDP = 'http://idp.test';

    protected static $keys = [];

    protected $server;
    protected $post;
    protected $get;

    public static function setUpBeforeClass(): void
    {
        foreach (['idp', 'sp'] as $entity) {
            $key = (new RsaKeyGen())->createPrivateKey();
            self::$keys[$entity] = ['key' => $key, 'certificate' => (new X509CertificateGen())->createX509Certificate($key)];
        }
    }

    protected function setUp(): void
    {
        $this->server = $_SERVER;
        $this->post = $_POST;
        $this->get = $_GET;
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        $_POST = $this->post;
        $_GET = $this->get;
    }

    public function testReceiveResponseWithRsa15EncryptedAssertion()
    {
        $this->post($this->createResponse(XMLSecurityKey::RSA_1_5));

        $this->assertResponseIsAccepted();
    }

    public function testReceiveResponseWithRsaOaepEncryptedAssertion()
    {
        $this->post($this->createResponse(XMLSecurityKey::RSA_OAEP_MGF1P));

        $this->assertResponseIsAccepted();
    }

    public function testReceiveResponseWithPlainAssertion()
    {
        $this->post($this->createResponse(null));

        $this->assertResponseIsAccepted();
    }

    public function testReceiveTamperedResponse()
    {
        $this->post(str_replace('_response1', '_response2', $this->createResponse(XMLSecurityKey::RSA_1_5)));

        $saml = $this->createSaml();
        $response = $saml->receiveSamlResponse();

        $this->expectException(SamlException::class);

        $saml->validateResponse($response, null);
    }

    public function testReceiveLogoutRequestWithPostBinding()
    {
        $request = (new LogoutRequest())
            ->setID('_logout1')
            ->setIssueInstant(new \DateTime())
            ->setIssuer(new Issuer(self::IDP))
            ->setNameID(new NameID('jdoe'))
            ->setDestination(self::SP . '/logout.php')
            ->setSignature($this->createIdpSignature());

        $this->post($this->serialize($request), 'SAMLRequest');

        $saml = $this->createSaml();
        $request = $saml->receiveLogoutRequest();

        $this->assertInstanceOf(LogoutRequest::class, $request);
        $this->assertTrue($saml->hasSignature($request));

        $saml->validateLogoutRequest($request, (new User())->setUserName('jdoe'));

        $this->assertNull($saml->receiveSamlResponse());
    }

    public function testReceiveNothing()
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['foo' => 'bar'];
        $_GET = [];

        $this->assertNull($this->createSaml()->receiveSamlResponse());
    }

    public function testMessagesAreSignedWithSha1()
    {
        $saml = $this->createSaml();

        $location = $saml->getHttpRedirectBindingResponse()->getHeaderLine('Location');
        parse_str(parse_url($location, PHP_URL_QUERY), $query);

        $this->assertStringStartsWith(self::IDP . '/sso?SAMLRequest=', $location);
        $this->assertEquals(XMLSecurityKey::RSA_SHA1, $query['SigAlg']);
        $this->assertNotEmpty($query['Signature']);
        $this->assertNotEmpty($query['RelayState']);

        $html = (string) $saml->getHttpPostBindingResponse(
            $saml->prepareLogoutRequest((new User())->setUserName('jdoe'), '_session')
        )->getBody();

        $this->assertStringContainsString('action="' . self::IDP . '/logout"', $html);
        $this->assertEquals(1, preg_match('/name="SAMLRequest" value="([^"]+)"/', $html, $matches));

        $xml = base64_decode($matches[1]);

        $this->assertStringContainsString('<ds:SignatureMethod Algorithm="' . XMLSecurityKey::RSA_SHA1 . '"', $xml);
        $this->assertStringContainsString('<ds:DigestMethod Algorithm="' . XMLSecurityDSig::SHA1 . '"', $xml);
    }

    protected function assertResponseIsAccepted()
    {
        $saml = $this->createSaml();
        $response = $saml->receiveSamlResponse();

        $this->assertInstanceOf(Response::class, $response);
        $this->assertEquals('RS-123', $response->getRelayState());

        $saml->validateResponse($response, 'RS-123');

        $this->assertCount(1, $response->getAllAssertions());

        $user = $saml->retrieveUserFromAssertion($response->getFirstAssertion());

        $this->assertInstanceOf(User::class, $user);
        $this->assertEquals('jdoe', $user->getUserName());
        $this->assertEquals('ADMIN', $user->getCurrentRole());
        $this->assertEquals('_session', $response->getFirstAssertion()->getFirstAuthnStatement()->getSessionIndex());
    }

    protected function createSaml()
    {
        $idp = (new EntityDescriptor(self::IDP))->addItem(
            (new IdpSsoDescriptor())
                ->setWantAuthnRequestsSigned(true)
                ->addKeyDescriptor(new KeyDescriptor(KeyDescriptor::USE_SIGNING, $this->certificate('idp')))
                ->addKeyDescriptor(new KeyDescriptor(KeyDescriptor::USE_ENCRYPTION, $this->certificate('idp')))
                ->addSingleLogoutService(
                    new SingleLogoutService(self::IDP . '/logout', SamlConstants::BINDING_SAML2_HTTP_POST)
                )
                ->addSingleSignOnService(
                    new SingleSignOnService(self::IDP . '/sso', SamlConstants::BINDING_SAML2_HTTP_REDIRECT)
                )
        );

        $metadata = new Metadata();
        $metadata->setIdentityProvider($idp);
        $metadata->setServiceProvider(
            $metadata->createEntityDescriptor(
                (new MetadataBuilder())->build(
                    self::SP,
                    self::SP . '/acs.php',
                    self::SP . '/logout.php',
                    $this->certificate('sp')
                )
            )
        );

        return new Saml($metadata, self::$keys['sp']['key']);
    }

    /**
     * Create a Response like the Identity Provider does
     *
     * @param string|null $keyTransport Key transport algorithm, null for an assertion which is not encrypted
     *
     * @return string
     */
    protected function createResponse($keyTransport)
    {
        $response = (new Response())
            ->setStatus(new Status(new StatusCode(SamlConstants::STATUS_SUCCESS)))
            ->setID('_response1')
            ->setIssueInstant(new \DateTime())
            ->setIssuer(new Issuer(self::IDP))
            ->setDestination(self::SP . '/acs.php')
            ->setSignature($this->createIdpSignature());

        $assertion = (new Assertion())
            ->setId('_assertion1')
            ->setIssueInstant(new \DateTime())
            ->setIssuer(new Issuer(self::IDP))
            ->addItem(
                (new AttributeStatement())
                    ->addAttribute(
                        new Attribute('user_entity', json_encode((new User())->setUserName('jdoe')->toArray()))
                    )
                    ->addAttribute(new Attribute(ClaimTypes::ROLE, 'ADMIN'))
            )
            ->addItem((new AuthnStatement())->setAuthnInstant(new \DateTime())->setSessionIndex('_session'));

        if ($keyTransport) {
            $assertion->setSignature($this->createIdpSignature());

            $encrypted = new EncryptedAssertionWriter(XMLSecurityKey::AES128_CBC, $keyTransport);
            $encrypted->encrypt($assertion, KeyHelper::createPublicKey($this->certificate('sp')));

            $response->addEncryptedAssertion($encrypted);
        } else {
            $response->addAssertion($assertion);
        }

        return $this->serialize($response);
    }

    protected function createIdpSignature()
    {
        return new SignatureWriter(
            $this->certificate('idp'),
            KeyHelper::createPrivateKey(self::$keys['idp']['key'], '', false, XMLSecurityKey::RSA_SHA1),
            XMLSecurityDSig::SHA1
        );
    }

    protected function certificate($entity)
    {
        return (new X509Certificate())->loadPem(self::$keys[$entity]['certificate']);
    }

    protected function serialize($message)
    {
        $context = new SerializationContext();
        $message->serialize($context->getDocument(), $context);

        return $context->getDocument()->saveXML();
    }

    protected function post($xml, $parameter = 'SAMLResponse')
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['HTTP_HOST'] = 'sp.test';
        $_SERVER['REQUEST_URI'] = '/acs.php';
        $_GET = [];
        $_POST = [$parameter => base64_encode($xml), 'RelayState' => 'RS-123'];
    }
}
