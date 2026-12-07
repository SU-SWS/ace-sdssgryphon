<?php

namespace Drupal\stanford_person_importer;

use Drupal\Core\Url;

/**
 * Stanford CAP API interface for CAP service.
 *
 * @package Drupal\stanford_person_importer
 */
interface CapInterface {

  /**
   * CAP API gateway url, used for organization and profile data.
   *
   * Override with $settings['CAP_API_URL'] in a settings.php file.
   */
  const API_URL = 'https://api.med.stanford.edu';

  /**
   * Authentication url.
   *
   * Override with $settings['CAP_AUTH_URL'] in a settings.php file.
   */
  const AUTH_URL = 'https://authz.med.stanford.edu/oauth2/token';

  /**
   * The profiles API path, appended to the API url.
   */
  const PROFILES_PATH = '/profiles/v1';

  /**
   * The actual CAP API, when the API url is not overridden.
   */
  const CAP_URL = self::API_URL . self::PROFILES_PATH;

  /**
   * Set the CAP Client ID.
   *
   * @param string $client_id
   *   Client ID.
   *
   * @return self
   *   CAP service with client ID saved.
   */
  public function setClientId(string $client_id): self;

  /**
   * Set the CAP Password.
   *
   * @param string $secret
   *   Password.
   *
   * @return self
   *   CAP service with client secret saved.
   */
  public function setClientSecret(string $secret): self;

  /**
   * Get the url for CAPx for the given organizations.
   *
   * @param string[] $organizations
   *   Organization codes.
   * @param bool $children
   *   Include all children of the organizations.
   *
   * @return \Drupal\Core\Url
   *   CAPx URLs.
   */
  public function getOrganizationUrl(array $organizations, bool $children = FALSE): Url;

  /**
   * Get the url for CAP for given workgroups.
   *
   * @param string[] $workgroups
   *   Commas separated list of workgroups.
   *
   * @return \Drupal\Core\Url
   *   CAPx URL.
   */
  public function getWorkgroupUrl(array $workgroups): Url;

  /**
   * Get the url for CAP with the given list of SunetIDs.
   *
   * @param string[] $sunetids
   *   Array of sunetIDs.
   *
   * @return \Drupal\Core\Url
   *   CAPx URL.
   */
  public function getSunetUrl(array $sunetids): Url;

  /**
   * Get the total number of profiles for the given cap url.
   *
   * @param \Drupal\Core\Url $url
   *   Cap API Url.
   *
   * @return int
   *   Total number of profiles.
   */
  public function getTotalProfileCount(Url $url): int;

  /**
   * Test the connection with the username and passwords is valid.
   *
   * @return bool
   *   The connection was successful.
   */
  public function testConnection(): bool;

  /**
   * Sync the organization database with the api data from CAP.
   */
  public function updateOrganizations(): void;

}
