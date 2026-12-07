<?php

namespace Drupal\Tests\stanford_person_importer\Unit;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\PathProcessor\OutboundPathProcessorInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\Url;
use Drupal\Core\Utility\UnroutedUrlAssembler;
use Drupal\stanford_person_importer\Cap;
use Drupal\taxonomy\TermInterface;
use Drupal\Tests\UnitTestCase;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Psr7\Request as GuzzleRequest;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Stream;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Class CapTest.
 *
 * @group stanford_person_importer
 * @coversDefaultClass \Drupal\stanford_person_importer\Cap
 */
class CapTest extends UnitTestCase {

  /**
   * Cap service.
   *
   * @var \Drupal\stanford_person_importer\Cap
   */
  protected $service;

  /**
   * The response code mock guzzle will return.
   *
   * @var int
   */
  protected $guzzleStatusCode = 200;

  /**
   * Response body the mock guzzle will return.
   *
   * @var string
   */
  protected $guzzleBody = '';

  /**
   * The simulated cache data object.
   *
   * @var \stdClass
   */
  protected $cacheData;

  /**
   * Requests made to the mock guzzle client: method, url and options.
   *
   * @var array
   */
  protected $requests = [];

  /**
   * {@inheritDoc}
   */
  public function setup(): void {
    parent::setUp();
    $guzzle = $this->createMock(ClientInterface::class);
    $guzzle->method('request')
      ->will($this->returnCallback([$this, 'guzzleRequestCallback']));

    $entity_type_manager = $this->getEntityTypeManager();

    $cache = $this->createMock(CacheBackendInterface::class);
    $cache->method('get')->willReturnReference($this->cacheData);

    $database = $this->createMock(Connection::class);

    $logger = $this->createMock(LoggerChannelInterface::class);

    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->wilLReturn($logger);

    $this->service = new Cap($guzzle, $entity_type_manager, $cache, $database, $logger_factory);

    $request_stack = new RequestStack();
    $request_stack->push(new Request());
    $path_processor = $this->createMock(OutboundPathProcessorInterface::class);
    $unrouted_assembler = new UnroutedUrlAssembler($request_stack, $path_processor);

    $container = new ContainerBuilder();
    $container->set('stanford_person_importer.cap', $this->service);
    $container->set('string_translation', $this->getStringTranslationStub());
    $container->set('unrouted_url_assembler', $unrouted_assembler);
    \Drupal::setContainer($container);
  }

  /**
   * {@inheritDoc}
   */
  protected function tearDown(): void {
    // Don't leak settings overrides or retry waits into other tests.
    new Settings([]);
    Cap::resetRetryWait();
    parent::tearDown();
  }

  /**
   * Get a mock entity type manager service.
   */
  protected function getEntityTypeManager() {
    $entity_query = $this->createMock(QueryInterface::class);
    $entity_query->method('accessCheck')->willReturnSelf();
    $entity_query->method('condition')->willReturnSelf();
    $entity_query->method('execute')->willReturn([]);

    $entity = $this->createMock(TermInterface::class);

    $entity_storage = $this->createMock(EntityStorageInterface::class);
    $entity_storage->method('create')->willReturn($entity);
    $entity_storage->method('getQuery')->willReturn($entity_query);

    $entity_type_manager = $this->createMock(EntityTypeManagerInterface::class);
    $entity_type_manager->method('getStorage')->willReturn($entity_storage);

    return $entity_type_manager;
  }

  /**
   * Test the service credentials will work.
   */
  public function testCredentials() {
    $this->guzzleBody = json_encode([
      'expires_in' => 100,
      'access_token' => 'foo-bar-baz',
    ]);
    $success = $this->service->setClientId('foo')
      ->setClientSecret('bar')
      ->testConnection();
    $this->assertTrue($success);

    $this->guzzleStatusCode = 403;
    $this->assertFalse($this->service->testConnection());

    $this->guzzleStatusCode = 0;
    $this->assertFalse($this->service->testConnection());
  }

  /**
   * Cached access token will return successful connection.
   */
  public function testCachedResponses() {
    $this->cacheData = new \stdClass();
    $this->cacheData->data = ['access_token' => 'foo'];
    $this->assertTrue($this->service->testConnection());
  }

  /**
   * Form field validation will give form errors.
   */
  public function testFormValidateCredentials() {
    $element = ['#parents' => []];
    $form_state = new FormState();
    $form = [];

    $form_state->setValues([
      'su_person_cap_username' => [['value' => 'foo']],
      'su_person_cap_password' => [['value' => 'bar']],
    ]);
    $this->service::validateCredentials($element, $form_state, $form);
    $this->assertTrue($form_state::hasAnyErrors());
    $form_state->clearErrors();

    $this->guzzleBody = json_encode([
      'expires_in' => 100,
      'access_token' => 'foo-bar-baz',
    ]);
    $this->service::validateCredentials($element, $form_state, $form);
    $this->assertFalse($form_state::hasAnyErrors());
  }

  /**
   * Returned urls from the service will be properly formatted.
   */
  public function testUrls() {
    $url = urldecode($this->service->getOrganizationUrl(['foo', 'bar'])
      ->toString());
    $this->assertEquals('https://api.med.stanford.edu/profiles/v1?orgCodes=FOO,BAR', $url);

    $url = urldecode($this->service->getOrganizationUrl(['foo', 'bar'], TRUE)
      ->toString());
    $this->assertEquals('https://api.med.stanford.edu/profiles/v1?orgCodes=FOO,BAR&includeChildren=true', $url);

    $url = urldecode($this->service->getWorkgroupUrl(['foo:bar_-baz'])
      ->toString());
    $this->assertEquals('https://api.med.stanford.edu/profiles/v1?privGroups=FOO:BAR_-BAZ', $url);

    $url = urldecode($this->service->getSunetUrl(['foobarbaz'])->toString());
    $this->assertEquals('https://api.med.stanford.edu/profiles/v1?uids=foobarbaz&ps=1', $url);

    $sunets = array_fill(0, 20, 'foo');
    $url = urldecode($this->service->getSunetUrl($sunets)->toString());
    $this->assertEquals("https://api.med.stanford.edu/profiles/v1?uids=foo&ps=1", $url);
  }

  /**
   * The api will return an appropriate count.
   */
  public function testProfileCount() {
    $this->guzzleBody = json_encode([
      'totalCount' => 123,
      'expires_in' => 100,
      'access_token' => 'foo',
    ]);
    $this->assertEquals(123, $this->service->getTotalProfileCount(Url::fromUri('http://localhost')));

    $this->guzzleBody = NULL;
    $this->expectException(\JsonException::class);
    $this->assertEquals(0, $this->service->getTotalProfileCount(Url::fromUri('http://localhost')));
  }

  /**
   * The org codes will be stored in taxonomy terms.
   */
  public function testUpdateOrgs() {
    $body = [
      'expires_in' => 100,
      'access_token' => 'foo',
      'name' => 'foo',
      'orgCodes' => ['foo', 'bar'],
      'children' => [['name' => 'baz', 'orgCodes' => ['baz']]],
    ];
    $this->guzzleBody = json_encode($body);

    $this->assertNull($this->service->updateOrganizations());

    $this->cacheData = new \stdClass();
    $this->cacheData->data = $body;
    $this->assertNull($this->service->updateOrganizations());

    $this->cacheData = NULL;
    $this->guzzleBody = NULL;
    $this->expectException(\JsonException::class);
    $this->assertNull($this->service->updateOrganizations());
  }

  /**
   * Requests use the CAP gateway's authentication methods.
   */
  public function testGatewayAuthentication() {
    $this->guzzleBody = json_encode([
      'totalCount' => 20,
      'expires_in' => 3600,
      'access_token' => 'foo',
    ]);
    $this->service->setClientId('client')->setClientSecret('secret');
    $url = $this->service->getWorkgroupUrl(['test:group']);
    $this->assertEquals(20, $this->service->getTotalProfileCount($url));

    [$method, $url, $options] = $this->requests[0];
    $this->assertEquals('POST', $method);
    $this->assertEquals(Cap::AUTH_URL, $url);
    $this->assertEquals(['grant_type' => 'client_credentials'], $options['form_params']);
    $this->assertEquals(['client', 'secret'], $options['auth']);
    $this->assertArrayNotHasKey('query', $options);

    [$method, $url, $options] = $this->requests[1];
    $this->assertEquals('GET', $method);
    $this->assertStringStartsWith(Cap::API_URL . '/profiles/v1?', $url);
    $this->assertStringNotContainsString('access_token', $url);
    $this->assertEquals('Bearer foo', $options['headers']['Authorization']);
  }

  /**
   * Urls and credentials can be overridden in settings.php.
   */
  public function testSettingsOverrides() {
    new Settings([
      'CAP_API_URL' => 'https://api-dev.med.stanford.edu',
      'CAP_AUTH_URL' => 'https://authz-dev.med.stanford.edu/oauth2/token',
      'CAP_CLIENT_ID' => 'settings-client',
      'CAP_CLIENT_SECRET' => 'settings-secret',
    ]);
    $this->guzzleBody = json_encode([
      'totalCount' => 1,
      'expires_in' => 3600,
      'access_token' => 'foo',
    ]);
    $this->service->setClientId('client')->setClientSecret('secret');
    $this->service->getTotalProfileCount($this->service->getSunetUrl(['foo']));

    [, $url, $options] = $this->requests[0];
    $this->assertEquals('https://authz-dev.med.stanford.edu/oauth2/token', $url);
    $this->assertEquals(['settings-client', 'settings-secret'], $options['auth']);
    [, $url] = $this->requests[1];
    $this->assertStringStartsWith('https://api-dev.med.stanford.edu/profiles/v1?', $url);
  }

  /**
   * Rate limited requests are retried after the wait the gateway asks for.
   */
  public function testRateLimitRetry() {
    $responses = [
      new Response(200, [], json_encode(['access_token' => 'foo', 'expires_in' => 3600])),
      new Response(429, ['Retry-After' => '5', 'X-Gateway-Limit' => 'exceeded']),
      new Response(200, [], json_encode(['totalCount' => 7])),
    ];
    $guzzle = $this->createMock(ClientInterface::class);
    $guzzle->method('request')
      ->willReturnCallback(function ($method, $url) use (&$responses) {
        $response = array_shift($responses);
        if ($response->getStatusCode() >= 400) {
          throw new ClientException('Too many requests', new GuzzleRequest($method, $url), $response);
        }
        return $response;
      });

    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    $cache = $this->createMock(CacheBackendInterface::class);

    $service = new class($guzzle, $this->getEntityTypeManager(), $cache, $this->createMock(Connection::class), $logger_factory) extends Cap {

      /**
       * Seconds the service waited before each retry.
       *
       * @var int[]
       */
      public array $waits = [];

      /**
       * {@inheritDoc}
       */
      protected function wait(int $seconds): void {
        $this->waits[] = $seconds;
      }

    };

    $this->assertEquals(7, $service->getTotalProfileCount(Url::fromUri('http://localhost')));
    $this->assertEquals([5], $service->waits);

    // Once the process has used up its total retry wait, a rate limited
    // request fails right away instead of waiting again.
    // The mock cache never stores the token, so each count requests a token
    // first.
    $token = new Response(200, [], json_encode(['access_token' => 'foo', 'expires_in' => 3600]));
    $responses = [
      $token,
      new Response(429, ['Retry-After' => '100']),
      new Response(200, [], json_encode(['totalCount' => 8])),
      $token,
      new Response(429, ['Retry-After' => '100']),
    ];
    $this->assertEquals(8, $service->getTotalProfileCount(Url::fromUri('http://localhost')));
    $this->assertEquals([5, 100], $service->waits);

    $failed = FALSE;
    try {
      $service->getTotalProfileCount(Url::fromUri('http://localhost'));
    }
    catch (\Exception $e) {
      $failed = TRUE;
    }
    $this->assertTrue($failed, 'The rate limited request is not retried.');
    $this->assertEquals([5, 100], $service->waits);
    $this->assertEmpty($responses);
  }

  /**
   * Mock guzzle client request callback.
   */
  public function guzzleRequestCallback($method, $url, $options = []) {
    $this->requests[] = [$method, $url, $options];
    if ($this->guzzleStatusCode == 0) {
      throw new \Exception('It failed');
    }
    $response = $this->createMock(ResponseInterface::class);
    $response->method('getStatusCode')
      ->willReturnReference($this->guzzleStatusCode);

    $resource = fopen('php://memory','r+');
    fwrite($resource, $this->guzzleBody);
    rewind($resource);
    $body = new Stream($resource);

    $response->method('getBody')->willReturnReference($body);
    return $response;
  }

  /**
   * Retain the numbers in the workgroups and organizations.
   */
  public function testNumbers() {
    $this->assertStringContainsString('FOO:BAR123', urldecode($this->service->getWorkgroupUrl(['foo:bar123'])
      ->toString()));
    $this->assertStringContainsString('FOOBAR123', urldecode($this->service->getOrganizationUrl(['foo:bar123'])
      ->toString()));
  }

}
