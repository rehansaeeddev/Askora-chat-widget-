<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ShopSession extends Model
{
    protected $table = 'shop_sessions';

public $incrementing = false;

protected $keyType = 'string';

protected $fillable = [
    'id',
    'shop',
    'state',
    'is_online',
    'scope',
    'access_token',
    'expires',
];

protected $casts = [
    'is_online' => 'boolean',
    'expires' => 'datetime',
];

}
