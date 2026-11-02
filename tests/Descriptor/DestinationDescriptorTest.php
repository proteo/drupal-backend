<?php

namespace Proteo\DrupalBackend\Tests\Descriptor;

use PHPUnit\Framework\Attributes\DataProvider;
use Proteo\DrupalBackend\Descriptor\AuthType;
use Proteo\DrupalBackend\Descriptor\InvalidDescriptor;

class DestinationDescriptorTest extends DescriptorTestCase
{
    /**
     * @param  array<string, mixed>  $destination
     * @return array<string, mixed>
     */
    private function config(array $destination): array
    {
        return [...$this->fixture('article'), 'destinations' => ['submissions' => $destination]];
    }

    /**
     * @return array<string, mixed>
     */
    private function entry(): array
    {
        return ['source' => 'default', 'auth' => ['username' => 'uploader', 'password' => 'secret']];
    }

    public function test_destinations_are_optional_and_default_to_an_empty_array(): void
    {
        $this->assertSame([], $this->descriptor($this->fixture('article'))->destinations);
    }

    public function test_a_destination_reusing_a_source_copies_only_its_address(): void
    {
        $config = $this->fixture('article');
        $config['sources']['default']['jsonapi_path'] = 'api/';
        $config['sources']['default']['files_path'] = '/files';
        $config['destinations']['submissions'] = $this->entry();

        $destination = $this->descriptor($config)->destination('submissions');

        $this->assertSame($config['sources']['default']['base_url'], $destination->baseUrl);
        $this->assertSame('/api', $destination->jsonapiPath);
        $this->assertSame(AuthType::Basic, $destination->auth->type);
        $this->assertSame('uploader', $destination->auth->username);
        $this->assertSame([], $this->problems($config));
    }

    public function test_a_standalone_destination_is_normalised(): void
    {
        $destination = $this->descriptor($this->config([
            'base_url' => ' https://uploads.example.com/ ',
            'timeout' => '30',
            'auth' => ['type' => 'basic', 'username' => ' u ', 'password' => 'p'],
        ]))->destination('submissions');

        $this->assertSame('https://uploads.example.com', $destination->baseUrl);
        $this->assertSame('/jsonapi', $destination->jsonapiPath);
        $this->assertSame(['timeout' => '30'], $destination->overrides);
        $this->assertSame('u', $destination->auth->username);
    }

    public function test_blank_environment_values_do_not_fail_boot_but_are_listed(): void
    {
        $config = $this->config(['base_url' => '', 'auth' => ['username' => null, 'password' => '']]);

        $this->assertSame([], $this->problems($config));
        $this->assertSame(
            ['base_url', 'auth.username', 'auth.password'],
            $this->descriptor($config)->destination('submissions')->blankKeys(),
        );
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidEntries(): array
    {
        $auth = ['username' => 'u', 'password' => 'p'];

        return [
            'unknown source' => [['source' => 'nope', 'auth' => $auth], 'destinations.submissions.source: unknown source [nope]'],
            'source and base_url' => [['source' => 'default', 'base_url' => 'https://a.test', 'auth' => $auth], 'declare either source or base_url, not both'],
            'neither' => [['auth' => $auth], 'declare either source'],
            'malformed base_url' => [['base_url' => 'ftp://a.test', 'auth' => $auth], 'must start with http:// or https://'],
            'timeout below one' => [['source' => 'default', 'timeout' => 0, 'auth' => $auth], 'destinations.submissions.timeout'],
        ];
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    #[DataProvider('invalidEntries')]
    public function test_the_validator_reports_invalid_entries(array $entry, string $needle): void
    {
        $problems = $this->problems($this->config($entry));

        $this->assertNotEmpty(array_filter($problems, fn (string $p): bool => str_contains($p, $needle)), implode("\n", $problems));
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function rejectedShapes(): array
    {
        return [
            'retries' => [['source' => 'default', 'retries' => 2, 'auth' => ['username' => 'u']], 'writes are never retried'],
            'retry delay' => [['source' => 'default', 'retry_delay_ms' => 5, 'auth' => ['username' => 'u']], 'writes are never retried'],
            'missing auth' => [['source' => 'default'], 'destinations.submissions.auth'],
            'unknown auth type' => [['source' => 'default', 'auth' => ['type' => 'oauth']], 'expected one of [basic]'],
            'key of another type' => [['source' => 'default', 'auth' => ['type' => 'basic', 'token' => 'x']], 'not a key of auth type [basic]'],
            'non-integer timeout' => [['source' => 'default', 'timeout' => 'soon', 'auth' => ['username' => 'u']], 'an integer is required'],
        ];
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    #[DataProvider('rejectedShapes')]
    public function test_the_factory_rejects_malformed_entries(array $entry, string $message): void
    {
        $this->expectException(InvalidDescriptor::class);
        $this->expectExceptionMessage($message);

        $this->descriptor($this->config($entry));
    }
}
