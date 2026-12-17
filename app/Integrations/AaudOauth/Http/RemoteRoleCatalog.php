<?php

namespace App\Integrations\AaudOauth\Http;

use App\Integrations\AaudOauth\Exceptions\AaudOauthRequestException;
use DateTimeImmutable;

/** GET evidence, independent from PUT receipts and local catalog authority. */
final readonly class RemoteRoleCatalog
{
    private function __construct(public array $data) {}

    public static function fromResponse(mixed $data): self
    {
        if (! is_array($data) || ($data['application_code'] ?? null) !== 'pazysalvo'
            || ! is_int($data['version'] ?? null) || $data['version'] < 0 || $data['version'] > 9007199254740991
            || ! is_bool($data['initialized'] ?? null) || $data['initialized'] !== ($data['version'] > 0)
            || ! array_key_exists('roles_synced_at', $data)
            || ! is_array($data['roles'] ?? null) || ! array_is_list($data['roles'])) {
            throw new AaudOauthRequestException('invalid_response', 200);
        }
        $date = $data['roles_synced_at'];
        if (! $data['initialized']) {
            if ($date !== null || $data['roles'] !== []) {
                throw new AaudOauthRequestException('invalid_response', 200);
            }
        } else {
            $parsed = is_string($date) && preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00\z/D', $date)
                ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $date) : false;
            if (! $parsed || $parsed->format('Y-m-d\TH:i:sP') !== $date) {
                throw new AaudOauthRequestException('invalid_response', 200);
            }
        }
        $seen = [];
        foreach ($data['roles'] as $role) {
            if (! is_array($role) || ! is_string($role['code'] ?? null)
                || ! preg_match('/\A[a-z0-9][a-z0-9_.:-]{0,79}\z/D', $role['code']) || isset($seen[$role['code']])
                || ! is_string($role['name'] ?? null) || trim($role['name']) === ''
                || ! mb_check_encoding($role['name'], 'UTF-8') || mb_strlen($role['name']) > 255
                || preg_match('/[\x00-\x1f\x7f]/u', $role['name'])
                || ! array_key_exists('description', $role)
                || ($role['description'] !== null && (! is_string($role['description']) || ! mb_check_encoding($role['description'], 'UTF-8')))
                || ! is_bool($role['active'] ?? null) || ! is_bool($role['deleted_at_source'] ?? null)
                || ($role['deleted_at_source'] && $role['active'])) {
                throw new AaudOauthRequestException('invalid_response', 200);
            }
            $seen[$role['code']] = true;
        }
        // Historical rows are unbounded by the PUT's limit of 1000 current roles.
        $data = array_intersect_key($data, array_flip(['application_code', 'version', 'initialized', 'roles_synced_at', 'roles']));
        $data['roles'] = array_map(fn ($role) => array_intersect_key($role, array_flip(['code', 'name', 'description', 'active', 'deleted_at_source'])), $data['roles']);
        usort($data['roles'], fn ($a, $b) => strcmp($a['code'], $b['code']));

        return new self($data);
    }

    public function observation(): array
    {
        return $this->data + ['observed_at' => time(), 'source' => 'aaud_roles_api'];
    }

    public static function validateObservation(array $observation): void
    {
        self::fromResponse($observation);
        if (($observation['source'] ?? null) !== 'aaud_roles_api' || ! is_int($observation['observed_at'] ?? null)
            || abs(time() - $observation['observed_at']) > 30) {
            throw new AaudOauthRequestException('invalid_response', 200);
        }
    }
}
