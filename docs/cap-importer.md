# CAP person importer

The Stanford Person Importer (`su_stanford_person` migration) pulls profiles from the CAP API. The code lives in the profile's copy of `stanford_profile_helper`, at `docroot/profiles/sdss/sdss_profile/modules/stanford_profile_helper/modules/stanford_person/modules/stanford_person_importer`.

Each site's client ID and secret are entered on the importer config page (`/admin/config/importers/person-importer`).

## CAP API gateway

In December 2026, CAP moved to a new API gateway (SDSS-1660). The defaults are:

| What | Setting | Default |
|---|---|---|
| API (profiles and orgs) | `CAP_API_URL` | `https://api.med.stanford.edu` |
| OAuth token | `CAP_AUTH_URL` | `https://authz.med.stanford.edu/oauth2/token` |

The gateway requires the following:

- The token request is a POST, with `grant_type=client_credentials` in the body and the client ID and secret in HTTP basic auth. No scope is sent.
- The access token is sent in an `Authorization: Bearer` header. Tokens sent as an `access_token` query parameter are rejected.

## settings.php overrides

Any of these can go in a `settings.php` file, such as `keys/secrets.settings.php`:

```php
// Point at the dev gateway.
$settings['CAP_API_URL'] = 'https://api-dev.med.stanford.edu';
$settings['CAP_AUTH_URL'] = 'https://authz-dev.med.stanford.edu/oauth2/token';

// Use these credentials instead of the ones on the importer config page.
$settings['CAP_CLIENT_ID'] = '...';
$settings['CAP_CLIENT_SECRET'] = '...';
```

`CAP_AUTH_URL` also sets the token URL for the migration, which replaces the migration group's `base_uri` and `token_url` at runtime.

## Errors and rate limits

Failed requests are logged to the `stanford_person_importer` channel. Each entry includes the status code, the gateway's `X-Gateway-Limit` and `X-Gateway-Error` headers, and the response body.

- **Rate limits and outages (429, 502, 503):** on drush and cron runs, the request is retried up to 2 times. It waits as long as the `Retry-After` header asks, up to 2 minutes, or 1 minute and then 2 minutes when there is no header. All the waits in one drush or cron process are limited to 2 minutes in total, so later rate-limited requests in the same run fail right away. This matters because every `stanford_migrate` cron job loads the person migration, which calls the API. Page requests are not retried.
- **Failure to build the importer URLs:** the migration is disabled for that request, so existing people are not removed.
- **Bad credentials:** the token endpoint answers a known client ID with a wrong secret with `400 {"error":"invalid_request"}`, and an unknown client ID with `401 {"error":"invalid_client"}`.
