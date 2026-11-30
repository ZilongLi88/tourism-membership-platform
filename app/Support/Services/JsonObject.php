<?php

namespace App\Support\Services;

use InvalidArgumentException;
use stdClass;

/** Immutable canonical object; preserves nested object/list distinctions. */
final readonly class JsonObject
{
    public string $json;

    public function __construct(stdClass $value)
    {
        // Reject recursive/depth-invalid objects before walking the tree.
        json_encode($value, JSON_THROW_ON_ERROR);
        $this->json = json_encode(self::canonical($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function canonical(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $properties = get_object_vars($value);
            ksort($properties);
            $result = new stdClass;
            foreach ($properties as $key => $item) {
                if (in_array(strtolower($key), ['_schema_xact_id', 'password', 'password_hash', 'remember_token', 'reset_token', 'claim_token', 'session_payload'], true)) {
                    throw new InvalidArgumentException('Protected data is not application evidence.');
                }
                $result->{$key} = self::canonical($item);
            }

            return $result;
        }
        if (is_array($value) && array_is_list($value)) {
            return array_map(self::canonical(...), $value);
        }
        if ($value === null || is_string($value) || is_int($value) || is_bool($value)) {
            return $value;
        }

        throw new InvalidArgumentException('Use JSON objects/lists and exact scalar values; no floats or arbitrary objects.');
    }

    public function object(): stdClass
    {
        return json_decode($this->json, false, 512, JSON_THROW_ON_ERROR);
    }

    public function assertSame(self $other): void
    {
        if ($this->json !== $other->json) {
            throw new ApplicationError('idempotency_conflict');
        }
    }
}
