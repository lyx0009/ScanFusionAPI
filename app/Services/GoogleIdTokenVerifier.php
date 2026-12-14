<?php

namespace App\Services;

use DomainException;
use Google\Client;
use InvalidArgumentException;
use RuntimeException;
use UnexpectedValueException;

class GoogleIdTokenVerifier
{
    public function verify(string $idToken): ?array
    {
        $clientId = config('services.google.client_id');

        if (! is_string($clientId) || trim($clientId) === '') {
            throw new RuntimeException(
                'GOOGLE_WEB_CLIENT_ID is not configured.',
            );
        }

        $client = new Client(['client_id' => $clientId]);

        try {
            $payload = $client->verifyIdToken($idToken);
        } catch (
            DomainException
            | InvalidArgumentException
            | UnexpectedValueException
        ) {
            return null;
        }

        return is_array($payload) ? $payload : null;
    }
}