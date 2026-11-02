<?php

namespace Proteo\DrupalBackend\Validation;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Proteo\DrupalBackend\Descriptor\Descriptor;
use Proteo\DrupalBackend\Descriptor\Destination;

/**
 * Live checks of a Destination, without writing anything: one authenticated GET of the JSON:API root.
 *
 * It tells whether the root is reachable and whether Drupal accepted the credentials. Write permission and
 * read-write mode cannot be seen without a POST, so a passing Destination still carries a standing warning.
 * One attempt only: failed logins count towards Drupal's flood control, so a retry could lock the user out.
 */
final class DestinationChecks
{
    private const string JSON_API = 'application/vnd.api+json';

    public function __construct(private readonly Descriptor $descriptor) {}

    /**
     * @return list<CheckResult>
     */
    public function run(Destination $destination): array
    {
        $scope = "destination:$destination->name";

        // No request is made with values the environment has not provided.
        if (($blank = $destination->blankKeys()) !== []) {
            return [new CheckResult(
                CheckStatus::Fail,
                $scope,
                'Descriptor',
                'every environment-dependent value set',
                'descriptor incomplete: '.implode(', ', $blank).(count($blank) > 1 ? ' are blank' : ' is blank'),
                "Set the environment variables behind `destinations.$destination->name`.",
            )];
        }

        $url = $destination->baseUrl.$destination->jsonapiPath;
        $source = $destination->source !== null ? ($this->descriptor->sources[$destination->source]->overrides ?? []) : [];
        $http = $this->descriptor->http->with($source, "destinations.$destination->name")->with($destination->overrides, "destinations.$destination->name");

        try {
            $response = $destination->auth->applyTo(Http::withHeaders(['Accept' => self::JSON_API]))
                ->connectTimeout($http->connectTimeout)
                ->timeout($http->timeout)
                ->get($url);
        } catch (ConnectionException) {
            return [new CheckResult(CheckStatus::Fail, $scope, 'JSON:API root', "$url answers", 'connection failed', 'Check the destination\'s `base_url` (or its source) and `jsonapi_path`; contract section "Destinations".')];
        }

        if (! $response->successful()) {
            return [new CheckResult(CheckStatus::Fail, $scope, 'JSON:API root', "$url answers", 'HTTP '.$response->status(), 'A 404 means the path is wrong or the JSON:API module is off; contract section "Destinations".')];
        }

        if (! str_contains(strtolower($response->header('Content-Type')), self::JSON_API) || ! is_array($response->json())) {
            return [new CheckResult(CheckStatus::Fail, $scope, 'JSON:API root', "$url answers with JSON:API", 'not a JSON:API response', 'Check the path; something other than Drupal JSON:API answered.')];
        }

        $results = [new CheckResult(CheckStatus::Pass, $scope, 'JSON:API root', "$url answers", 'ok')];

        // Drupal treats bad credentials as an anonymous visitor, so only the `me` link proves who is asking.
        $results[] = is_string($response->json('meta.links.me.href')) || is_array($response->json('meta.links.me'))
            ? new CheckResult(CheckStatus::Pass, $scope, 'Credentials', 'accepted by Drupal', 'ok')
            : new CheckResult(CheckStatus::Fail, $scope, 'Credentials', 'accepted by Drupal', 'treated as anonymous', 'Wrong username or password, the HTTP Basic Authentication module is off, or the user is locked out by flood control (repeated failures); these look the same. Fix before running again.');

        if ($results[1]->status === CheckStatus::Pass) {
            $results[] = new CheckResult(CheckStatus::Warn, $scope, 'Write access', 'create permission and read-write mode', 'not verified', 'Writing is the only way to find out; follow the Drupal setup checklist in contract section "Destinations".');
        }

        return $results;
    }
}
