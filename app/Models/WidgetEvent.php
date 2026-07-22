<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WidgetEvent extends Model
{
    protected $fillable = ['shop', 'type', 'platform'];
}
