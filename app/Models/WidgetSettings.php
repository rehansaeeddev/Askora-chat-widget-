<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WidgetSettings extends Model
{
   protected $fillable = ['shop', 'welcome_message', 'offline_message', 'enabled', 'position', 'color', 'sync_status', 'last_synced_at', 'business_hours', 'timezone', 'currency', 'support_email', 'custom_instructions'];
protected $casts = ['enabled' => 'boolean', 'last_synced_at' => 'datetime', 'business_hours' => 'array'];

    public function isOpenNow(): bool
    {
        if (!$this->business_hours) {
            return true;
        }

        $now = now($this->timezone ?? 'UTC');
        $dayKey = strtolower($now->format('l'));
        $today = $this->business_hours[$dayKey] ?? null;

        if (!$today || ($today['closed'] ?? false)) {
            return false;
        }

        $currentTime = $now->format('H:i');

        return $currentTime >= ($today['open'] ?? '00:00') && $currentTime <= ($today['close'] ?? '23:59');
    }
}
