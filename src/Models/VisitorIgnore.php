<?php

namespace RPillz\LaravelVisitor\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use RPillz\LaravelVisitor\LaravelVisitor;

/**
 * @property int $id
 * @property string $type
 * @property string $value
 * @property bool $is_blocked
 * @property bool $is_automatic
 * @property Carbon|null $expires_at
 * @property Carbon|null $created_at
 */
class VisitorIgnore extends Model
{
    const UPDATED_AT = null;

    protected $fillable = ['type', 'value', 'is_blocked', 'is_automatic', 'expires_at'];

    protected $casts = [
        'created_at' => 'datetime',
        'is_blocked' => 'boolean',
        'is_automatic' => 'boolean',
        'expires_at' => 'datetime',
    ];

    public function getConnectionName(): string
    {
        return LaravelVisitor::resolveConnection();
    }

    protected static function booted(): void
    {
        static::created(function (self $ignore) {
            Cache::forget('visitor.ignore_list.'.LaravelVisitor::resolveConnection());

            $column = match ($ignore->type) {
                'ip' => 'ip_address',
                'user_id' => 'user_id',
                'user_agent' => 'user_agent',
                'header_fingerprint' => 'header_fingerprint',
                default => null,
            };

            if ($column !== null) {
                Visit::withoutGlobalScope('exclude_blocked')->where($column, $ignore->value)->delete();
            }
        });

        static::updated(function () {
            Cache::forget('visitor.ignore_list.'.LaravelVisitor::resolveConnection());
        });

        static::deleted(function () {
            Cache::forget('visitor.ignore_list.'.LaravelVisitor::resolveConnection());
        });
    }
}
