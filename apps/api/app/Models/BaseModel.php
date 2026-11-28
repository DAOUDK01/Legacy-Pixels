<?php

namespace App\Models;

use App\Support\Api;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Base for all portal models: server-generated UUID keys, UTC RFC 3339 serialization and a
 * `toApi()` representation in the camelCase JSON the portal expects.
 *
 * Mass assignment is unguarded on purpose: controllers must build attributes explicitly from
 * validated input (see App\Support\Api::input, which rejects unknown properties) and never pass
 * raw request payloads to create()/update().
 */
abstract class BaseModel extends Model
{
    use HasUuids;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    /** Columns never sent to API clients (internal references, hashes, encrypted values). */
    protected array $apiHidden = [];

    /** Columns that must be serialized as explicit null instead of being omitted. */
    protected array $apiNullable = [];

    protected function serializeDate(DateTimeInterface $date): string
    {
        return Carbon::instance($date)->utc()->format('Y-m-d\TH:i:s.v\Z');
    }

    /**
     * API representation: camelCase keys, null optionals omitted (so they are `undefined` for the
     * TypeScript client), hidden columns removed. Override to add derived fields.
     */
    public function toApi(): array
    {
        return $this->baseApi();
    }

    protected function baseApi(): array
    {
        $row = $this->attributesToArray();
        unset($row['uniq_marker']); // MySQL/MariaDB-only generated column (see database/PartialUnique.php)
        foreach ($this->apiHidden as $hidden) {
            unset($row[$hidden]);
        }
        $out = [];
        foreach ($row as $key => $value) {
            if ($value === null && ! in_array($key, $this->apiNullable, true)) {
                continue;
            }
            $out[$key] = $value;
        }

        return Api::camel($out);
    }
}
