<?php

namespace Tests\Unit\Integrations\AaudOauth;

use App\Integrations\AaudOauth\Exceptions\AaudOauthRequestException;
use App\Integrations\AaudOauth\Exceptions\TechnicalAuthenticationException;
use App\Integrations\AaudOauth\Http\AaudOauthClient;
use App\Integrations\AaudOauth\Http\RemoteRoleCatalog;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\NoDatabaseIntegrationTestCase;

class RoleCatalogReadTest extends NoDatabaseIntegrationTestCase
{
    private const API = 'https://auth.example.test/api/integrations/v1/applications/pazysalvo/roles';

    private const TOKEN_URL = 'https://id.example.test/token';

    protected function setUp(): void
    {
        parent::setUp();
        config(['aaud-oauth' => ['enabled' => true, 'api_url' => 'https://auth.example.test',
            'token_url' => self::TOKEN_URL, 'client_id' => 'pazysalvo-sync', 'client_secret' => 'fixture-secret',
            'connect_timeout' => 5, 'timeout' => 10, 'verify_tls' => true, 'ca_bundle' => null, 'token_expiry_leeway' => 30]]);
    }

    private static function catalog(): array
    {
        return ['application_code' => 'pazysalvo', 'version' => 7, 'initialized' => true,
            'roles_synced_at' => '2026-12-09T15:00:00+00:00', 'roles' => [
                ['code' => 'active', 'name' => 'Active', 'description' => null, 'active' => true, 'deleted_at_source' => false],
                ['code' => 'inactive', 'name' => 'Inactive', 'description' => 'Description', 'active' => false, 'deleted_at_source' => false],
                ['code' => 'removed', 'name' => 'Removed', 'description' => null, 'active' => false, 'deleted_at_source' => true],
            ]];
    }

    private function fake(mixed $body, int $status = 200): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([self::TOKEN_URL => Http::response(['access_token' => 'fixture-token', 'token_type' => 'Bearer', 'expires_in' => 300, 'scope' => 'roles.write']),
            self::API => is_callable($body) || $body instanceof PromiseInterface ? $body : Http::response($body, $status, ['Retry-After' => '12'])]);
    }

    public function test_get_uses_fixed_application_existing_scope_tls_timeouts_and_no_body(): void
    {
        Http::fake([self::TOKEN_URL => Http::response(['access_token' => 'fixture-token', 'token_type' => 'Bearer', 'expires_in' => 300, 'scope' => 'roles.write']),
            self::API => function ($request, $options) {
                $this->assertTrue($options['verify']);
                $this->assertFalse($options['allow_redirects']);
                $this->assertSame(5, $options['connect_timeout']);
                $this->assertSame(10, $options['timeout']);

                return Http::response(['data' => self::catalog()]);
            }]);
        $result = app(AaudOauthClient::class)->getRoleCatalog();
        $this->assertSame(self::catalog(), $result->data);
        $observation = $result->observation();
        RemoteRoleCatalog::validateObservation($observation);
        $this->assertSame('aaud_roles_api', $observation['source']);
        Http::assertSent(fn ($request) => $request->url() === self::API && $request->method() === 'GET' && $request->body() === ''
            && $request->hasHeader('Authorization', 'Bearer fixture-token') && $request->hasHeader('Accept', 'application/json'));
        Http::assertSent(fn ($request) => $request->url() === self::TOKEN_URL && $request['scope'] === 'roles.write');
        Http::assertSentCount(2);
    }

    public function test_uninitialized_and_initialized_empty_catalogs_are_distinct(): void
    {
        foreach ([0, 1] as $version) {
            $data = [...self::catalog(), 'version' => $version, 'initialized' => $version > 0,
                'roles_synced_at' => $version ? '2026-12-09T15:00:00+00:00' : null, 'roles' => []];
            $this->fake(['data' => $data]);
            $this->assertSame($data, app(AaudOauthClient::class)->getRoleCatalog()->data);
        }
    }

    public function test_history_is_not_truncated_to_the_put_limit(): void
    {
        $data = self::catalog();
        $data['roles'] = array_map(fn ($i) => ['code' => 'retired-'.$i, 'name' => 'Retired', 'description' => null,
            'active' => false, 'deleted_at_source' => true], range(1, 1001));
        $this->fake(['data' => $data]);
        $this->assertCount(1001, app(AaudOauthClient::class)->getRoleCatalog()->data['roles']);
    }

    public static function invalidResponses(): array
    {
        $cases = [['data' => null], ['data' => []], ['data' => self::catalog(), 'error' => null], ['data' => self::catalog(), 'error' => ['code' => 'oops']]];
        foreach (['application_code' => 'other', 'version' => '7', 'initialized' => false, 'roles_synced_at' => null,
            'roles' => null] as $key => $value) {
            $cases[] = ['data' => [...self::catalog(), $key => $value]];
        }
        foreach (['invalid', '2026-02-31T00:00:00+00:00', "2026-12-09T15:00:00+00:00\0"] as $date) {
            $cases[] = ['data' => [...self::catalog(), 'roles_synced_at' => $date]];
        }
        foreach ([-1, 9007199254740992, 0] as $version) {
            $cases[] = ['data' => [...self::catalog(), 'version' => $version]];
        }
        foreach (['code' => '../bad', 'name' => '', 'active' => 1, 'deleted_at_source' => true, 'description' => 42] as $key => $value) {
            $data = self::catalog();
            $data['roles'][0][$key] = $value;
            $cases[] = ['data' => $data];
        }
        $data = self::catalog();
        $data['roles'][] = $data['roles'][0];
        $cases[] = ['data' => $data];
        $data = self::catalog();
        unset($data['roles'][0]['description']);
        $cases[] = ['data' => $data];
        $cases[] = ['data' => [...self::catalog(), 'version' => 0, 'initialized' => false, 'roles_synced_at' => null]];

        return array_map(fn ($body) => [$body], [...$cases, '{invalid', 'null', '[]']);
    }

    #[DataProvider('invalidResponses')]
    public function test_invalid_response_never_becomes_empty_evidence(mixed $body): void
    {
        $this->fake($body);
        $this->expectException(AaudOauthRequestException::class);
        $this->expectExceptionMessage('inválido');
        app(AaudOauthClient::class)->getRoleCatalog();
    }

    public static function errors(): array
    {
        return [[401, 'unauthorized'], [403, 'forbidden'], [404, 'not_found'], [429, 'rate_limited'],
            [503, 'temporary'], [302, 'unexpected_response'], [204, 'unexpected_response']];
    }

    #[DataProvider('errors')]
    public function test_http_errors_are_classified_without_evidence_or_secret_disclosure(int $status, string $reason): void
    {
        $this->fake(['error' => ['code' => 'storage_unavailable', 'detail' => 'fixture-secret']], $status);
        try {
            app(AaudOauthClient::class)->getRoleCatalog();
            $this->fail('Expected error');
        } catch (AaudOauthRequestException $error) {
            $this->assertSame($reason, $error->reason);
            $this->assertSame($status, $error->httpStatus);
            $this->assertSame($status >= 400 ? 12 : null, $error->retryAfterSeconds);
            $this->assertStringNotContainsString('fixture-secret', (string) $error);
            $this->assertStringNotContainsString('fixture-token', (string) $error);
        }
    }

    public function test_connection_failure_returns_no_observation(): void
    {
        $this->fake(Http::failedConnection());
        $this->expectException(AaudOauthRequestException::class);
        app(AaudOauthClient::class)->getRoleCatalog();
    }

    public function test_timeout_returns_no_observation(): void
    {
        $this->fake(['data' => self::catalog()]);
        Http::fake([self::API => fn () => throw new ConnectionException('Request timed out')]);
        $this->expectException(AaudOauthRequestException::class);
        $this->expectExceptionMessage('tiempo');
        app(AaudOauthClient::class)->getRoleCatalog();
    }

    public function test_rejected_technical_credentials_prevent_catalog_get(): void
    {
        Http::fake([self::TOKEN_URL => Http::response(['error' => 'invalid_client'], 401)]);
        try {
            app(AaudOauthClient::class)->getRoleCatalog();
            $this->fail('Expected authentication failure');
        } catch (TechnicalAuthenticationException) {
            Http::assertSentCount(1);
            Http::assertNotSent(fn ($request) => $request->url() === self::API);
        }
    }

    public function test_expired_observation_is_rejected_without_http(): void
    {
        $this->expectException(AaudOauthRequestException::class);
        RemoteRoleCatalog::validateObservation(self::catalog() + ['source' => 'aaud_roles_api', 'observed_at' => time() - 31]);
    }
}
