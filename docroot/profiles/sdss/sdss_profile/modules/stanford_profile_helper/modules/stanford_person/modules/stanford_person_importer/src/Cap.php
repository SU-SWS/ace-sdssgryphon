<?php

namespace Drupal\stanford_person_importer;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\taxonomy\TermInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use Psr\Http\Message\ResponseInterface;

/**
 * Stanford CAP API helper service.
 *
 * @package Drupal\stanford_person_importer
 */
class Cap implements CapInterface {

  use StringTranslationTrait;

  /**
   * Gateway status codes that are worth retrying after a wait.
   */
  const RETRY_STATUS_CODES = [429, 502, 503];

  /**
   * How many times a rate limited or unavailable request is retried.
   */
  const MAX_RETRIES = 2;

  /**
   * The longest wait, in seconds, before a retry.
   *
   * The CAP gateway asks clients to wait 1-2 minutes after a 429.
   */
  const MAX_RETRY_WAIT = 120;

  /**
   * The most time, in seconds, one process spends waiting on retries.
   *
   * Every stanford_migrate cron job loads the person migration, which calls
   * the API. Without a total limit, each of those calls could wait during a
   * rate limit, and one cron run would stall for many minutes.
   */
  const MAX_TOTAL_RETRY_WAIT = 120;

  /**
   * Seconds this process has already spent waiting on retries.
   *
   * @var int
   */
  protected static $totalRetryWait = 0;

  /**
   * CAPx API username.
   *
   * @var string
   */
  protected $clientId;

  /**
   * CAPx API password.
   *
   * @var string
   */
  protected $clientSecret;

  /**
   * Guzzle client service.
   *
   * @var \GuzzleHttp\ClientInterface
   */
  protected $client;

  /**
   * Entity type manager service.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * Cache service.
   *
   * @var \Drupal\Core\Cache\CacheBackendInterface
   */
  protected $cache;

  /**
   * Database connection service.
   *
   * @var \Drupal\Core\Database\Connection
   */
  protected $database;

  /**
   * Database logging service.
   *
   * @var \Drupal\Core\Logger\LoggerChannelInterface
   */
  protected $logger;

  /**
   * Validate the form submission credentials are valid.
   *
   * @param array $element
   *   Password form element.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   Current form state.
   * @param array $form
   *   Complete form render array.
   */
  public static function validateCredentials(array $element, FormStateInterface $form_state, array $form) {
    $username = $form_state->getValue(['su_person_cap_username', 0, 'value']);
    $password = $form_state->getValue(['su_person_cap_password', 0, 'value']);

    // Call the service to test the connection.
    $success = \Drupal::service('stanford_person_importer.cap')
      ->setClientId($username)
      ->setClientSecret($password)
      ->testConnection();
    if (!$success) {
      $form_state->setError($element, 'Invalid CAP credentials.');
    }
  }

  /**
   * Capx constructor.
   *
   * @param \GuzzleHttp\ClientInterface $guzzle
   *   Guzzle http service.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   Entity Type Manager Service.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache
   *   Cache service.
   * @param \Drupal\Core\Database\Connection $database
   *   Database connection service.
   * @param \Drupal\Core\Logger\LoggerChannelFactoryInterface $logger_factory
   *   Database logging service.
   */
  public function __construct(ClientInterface $guzzle, EntityTypeManagerInterface $entity_type_manager, CacheBackendInterface $cache, Connection $database, LoggerChannelFactoryInterface $logger_factory) {
    $this->client = $guzzle;
    $this->entityTypeManager = $entity_type_manager;
    $this->cache = $cache;
    $this->database = $database;
    $this->logger = $logger_factory->get('stanford_person_importer');
  }

  /**
   * {@inheritDoc}
   */
  public function setClientId(string $client_id): self {
    // Credentials in settings.php take priority over the config pages values.
    $this->clientId = self::getClientIdOverride() ?: $client_id;
    return $this;
  }

  /**
   * {@inheritDoc}
   */
  public function setClientSecret(string $secret): self {
    $this->clientSecret = self::getClientSecretOverride() ?: $secret;
    return $this;
  }

  /**
   * Get the client ID set in settings.php, if any.
   *
   * @return string
   *   Client ID, or an empty string.
   */
  public static function getClientIdOverride(): string {
    return (string) Settings::get('CAP_CLIENT_ID', '');
  }

  /**
   * Get the client secret set in settings.php, if any.
   *
   * @return string
   *   Client secret, or an empty string.
   */
  public static function getClientSecretOverride(): string {
    return (string) Settings::get('CAP_CLIENT_SECRET', '');
  }

  /**
   * Get the API url.
   *
   * @param string $path
   *   API path to append.
   * @param array $options
   *   Options to pass into the Url::fromUri() method.
   *
   * @return \Drupal\Core\Url
   *   Full url of the API.
   */
  public static function getApiUrl(string $path = '', array $options = []): Url {
    return Url::fromUri(rtrim(Settings::get('CAP_API_URL', self::API_URL), '/') . $path, $options);
  }

  /**
   * Get the OAuth token url.
   *
   * @return string
   *   Full url of the OAuth token service.
   */
  public static function getAuthUrl(): string {
    return Settings::get('CAP_AUTH_URL', self::AUTH_URL);
  }

  /**
   * Call the API and return the response.
   *
   * Rate limited (429) or unavailable (502, 503) requests are retried after
   * the wait the gateway asks for. Every failure is logged with the gateway's
   * headers, which tell rate limits and gateway errors apart from bad
   * credentials or CAP API errors.
   *
   * @param \Drupal\Core\Url|string $url
   *   API Url.
   * @param array $options
   *   Guzzle request options.
   * @param string $method
   *   HTTP method.
   *
   * @return bool|array
   *   Response string or false if failed.
   */
  protected function getApiResponse(Url|string $url, array $options = [], string $method = 'GET') {
    $url = $url instanceof Url ? $url->toString(TRUE)->getGeneratedUrl() : $url;
    $attempt = 0;
    while (TRUE) {
      try {
        $response = $this->client->request($method, $url, $options);
        break;
      }
      catch (GuzzleException | \Exception $e) {
        $error_response = $e instanceof RequestException ? $e->getResponse() : NULL;
        $wait = $this->getRetryWait($error_response, $attempt);
        $context = [
          '@status' => $error_response ? $error_response->getStatusCode() : 'none',
          '@limit' => $error_response ? ($error_response->getHeaderLine('X-Gateway-Limit') ?: 'none') : 'none',
          '@error' => $error_response ? ($error_response->getHeaderLine('X-Gateway-Error') ?: 'none') : 'none',
          // Guzzle puts the response body, like {"error":"invalid_request"},
          // on a new line in the message.
          '@message' => preg_replace('/\s+/', ' ', $e->getMessage()),
          '@wait' => $wait,
        ];

        if ($wait !== NULL) {
          $this->logger->warning('CAP API request failed with status @status (X-Gateway-Limit: @limit, X-Gateway-Error: @error). Retrying in @wait seconds.', $context);
          $this->wait($wait);
          $attempt++;
          continue;
        }

        $this->cache->delete('cap:access_token');
        // Most errors originate from the API itself, log the error and let it
        // fall over.
        $this->logger->error('CAP API request failed with status @status (X-Gateway-Limit: @limit, X-Gateway-Error: @error): @message', $context);
        throw new \Exception($e->getMessage(), 0, $e);
      }
    }
    return $response->getStatusCode() == 200 ? json_decode((string) $response->getBody(), TRUE, 512, JSON_THROW_ON_ERROR) : FALSE;
  }

  /**
   * Get how long to wait before retrying a failed request.
   *
   * Only command line requests (drush and cron) wait, so a page request is
   * never held up for minutes. All the waits in one process together are
   * limited to MAX_TOTAL_RETRY_WAIT, after which requests fail right away.
   *
   * @param \Psr\Http\Message\ResponseInterface|null $response
   *   The failed response, if there was one.
   * @param int $attempt
   *   How many retries have already been made.
   *
   * @return int|null
   *   Seconds to wait, or NULL if the request should not be retried.
   */
  protected function getRetryWait(?ResponseInterface $response, int $attempt): ?int {
    if (
      !$response ||
      PHP_SAPI !== 'cli' ||
      $attempt >= self::MAX_RETRIES ||
      !in_array($response->getStatusCode(), self::RETRY_STATUS_CODES)
    ) {
      return NULL;
    }
    $retry_after = $response->getHeaderLine('Retry-After');
    // Without a Retry-After header, back off for 1 minute, then 2.
    $wait = max(is_numeric($retry_after) ? (int) $retry_after : 60 * ($attempt + 1), 1);
    if ($wait > self::MAX_RETRY_WAIT || static::$totalRetryWait + $wait > self::MAX_TOTAL_RETRY_WAIT) {
      return NULL;
    }
    static::$totalRetryWait += $wait;
    return $wait;
  }

  /**
   * Reset the time this process has spent waiting on retries.
   */
  public static function resetRetryWait(): void {
    static::$totalRetryWait = 0;
  }

  /**
   * Wait before retrying a request.
   *
   * @param int $seconds
   *   Seconds to wait.
   */
  protected function wait(int $seconds): void {
    sleep($seconds);
  }

  /**
   * Get the Guzzle options to authenticate a CAP API request.
   *
   * The CAP gateway only accepts the access token in a bearer token header.
   *
   * @return array
   *   Guzzle request options.
   */
  protected function getAuthenticatedRequestOptions(): array {
    return ['headers' => ['Authorization' => 'Bearer ' . $this->getAccessToken()]];
  }

  /**
   * {@inheritDoc}
   */
  public function getOrganizationUrl(array $organizations, bool $children = FALSE): Url {
    $organizations = preg_replace('/[^A-Z,0-9]/', '', strtoupper(implode(',', array_unique($organizations))));
    $query = ['orgCodes' => $organizations];
    if ($children) {
      $query['includeChildren'] = 'true';
    }
    return self::getApiUrl(self::PROFILES_PATH, ['query' => $query]);
  }

  /**
   * {@inheritDoc}
   */
  public function getWorkgroupUrl(array $workgroups): Url {
    $workgroups = preg_replace('/[^A-Z,:~\-_0-9]/', '', strtoupper(implode(',', array_unique($workgroups))));
    return self::getApiUrl(self::PROFILES_PATH, ['query' => ['privGroups' => $workgroups]]);
  }

  /**
   * {@inheritDoc}
   */
  public function getSunetUrl(array $sunetids): Url {
    $sunetids = array_unique($sunetids);
    $query = ['uids' => implode(',', $sunetids), 'ps' => count($sunetids)];
    return self::getApiUrl(self::PROFILES_PATH, ['query' => $query]);
  }

  /**
   * {@inheritDoc}
   */
  public function getTotalProfileCount(Url $url): int {
    $url->mergeOptions(['query' => ['ps' => 1]]);
    $response = $this->getApiResponse($url, $this->getAuthenticatedRequestOptions());
    return (int) ($response['totalCount'] ?? 0);
  }

  /**
   * {@inheritDoc}
   */
  public function testConnection(): bool {
    $this->cache->invalidate('cap:access_token');
    try {
      return !empty($this->getAccessToken());
    }
    catch (\Throwable $e) {
      $this->logger->error('Unable to connect to CAP Api: %message', ['%message' => $e->getMessage()]);
    }
    return FALSE;
  }

  /**
   * {@inheritDoc}
   */
  public function updateOrganizations(): void {
    $this->insertOrgData($this->getOrgData());
  }

  /**
   * Insert the given organization data into the database.
   *
   * @param array $org_data
   *   Keyed array of organization data.
   * @param \Drupal\taxonomy\TermInterface|null $parent
   *   The organization parent if one exists.
   *
   * @throws \Exception
   */
  protected function insertOrgData(array $org_data, ?TermInterface $parent = NULL): void {
    if (!isset($org_data['orgCodes'])) {
      return;
    }

    $term_storage = $this->entityTypeManager->getStorage('taxonomy_term');
    $tids = $term_storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('vid', 'cap_org_codes')
      ->condition('su_cap_org_code', $org_data['orgCodes'], 'IN')
      ->execute();

    if (empty($tids)) {
      /** @var \Drupal\taxonomy\TermInterface $term */
      $term = $term_storage->create([
        'name' => preg_replace('/ \(.*?$/', '', $org_data['name']),
        'vid' => 'cap_org_codes',
        'su_cap_org_code' => $org_data['orgCodes'],
      ]);

      if ($parent) {
        $term->set('parent', $parent->id());
      }
      $term->save();
      $parent = $term;
    }
    else {
      $parent = $term_storage->load(reset($tids));
    }

    if (!empty($org_data['children'])) {
      foreach ($org_data['children'] as $child) {
        $this->insertOrgData($child, $parent);
      }
    }
  }

  /**
   * Get the organization data array from the API.
   *
   * @return array
   *   Keyed array of all organization data.
   */
  protected function getOrgData(): array {
    if ($cache = $this->cache->get('cap:org_data')) {
      return $cache->data;
    }

    // AA00 is the root level of all Stanford.
    $result = $this->getApiResponse(self::getApiUrl('/cap/v1/orgs/AA00'), $this->getAuthenticatedRequestOptions());

    if ($result) {
      $this->cache->set('cap:org_data', $result, time() + 60 * 60 * 24 * 7, [
        'cap',
        'cap:org-data',
      ]);
      return $result;
    }
    return [];
  }

  /**
   * Get the API token for CAP.
   *
   * @return string|null
   *   API Token.
   */
  protected function getAccessToken(): ?string {
    if ($cache = $this->cache->get('cap:access_token')) {
      return $cache->data['access_token'];
    }

    // The CAP gateway only accepts the grant type in the POST body.
    $result = $this->getApiResponse(self::getAuthUrl(), [
      'form_params' => ['grant_type' => 'client_credentials'],
      'auth' => [$this->clientId, $this->clientSecret],
    ], 'POST');
    if (empty($result['access_token'])) {
      return NULL;
    }

    // Expire the cached token a little before the token itself expires. A
    // fixed one hour margin would never cache a one hour token, and every
    // request would fetch a new token.
    $expires_in = (int) ($result['expires_in'] ?? 3600);
    $this->cache->set('cap:access_token', $result, time() + (int) ($expires_in * 0.9), [
      'cap',
      'cap:token',
    ]);

    return $result['access_token'];
  }

}
