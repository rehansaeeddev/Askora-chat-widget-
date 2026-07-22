<?php

namespace App\Services;

use App\Models\ShopSession;
use Shopify\Auth\Session;
use Shopify\Auth\SessionStorage;

class EloquentSessionStorage implements SessionStorage
{
    public function storeSession(Session $session): bool
    {
        ShopSession::updateOrCreate(
            ['id' => $session->getId()],
            [
                'shop' => $session->getShop(),
                'state' => $session->getState(),
                'is_online' => $session->isOnline(),
                'scope' => $session->getScope(),
                'access_token' => $session->getAccessToken(),
                'expires' => $session->getExpires(),
            ],
        );

        return true;
    }

    public function loadSession(string $sessionId)
    {
        $row = ShopSession::find($sessionId);

        if (!$row) {
            return null;
        }

        $session = new Session($row->id, $row->shop, (bool) $row->is_online, $row->state);

        if ($row->scope) {
            $session->setScope($row->scope);
        }

        if ($row->access_token) {
            $session->setAccessToken($row->access_token);
        }

        return $session;
    }

    public function deleteSession(string $sessionId): bool
    {
        ShopSession::destroy($sessionId);

        return true;
    }
}

