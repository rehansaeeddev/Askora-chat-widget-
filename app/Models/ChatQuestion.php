<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ChatQuestion extends Model
{
    protected $fillable = ['shop', 'question', 'history', 'answer', 'status', 'products', 'session_token', 'ip_address', 'sender'];
protected $casts = ['history' => 'array', 'products' => 'array'];

}
