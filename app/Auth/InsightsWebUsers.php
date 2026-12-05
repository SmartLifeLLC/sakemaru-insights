<?php

namespace App\Auth;

use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use SensitiveParameter;

final class InsightsWebUsers extends EloquentUserProvider
{
    public static function allows(?string $email): bool
    {
        $email = strtolower(trim($email ?? ''));

        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false
            && ! str_contains($email, '*')
            && in_array($email, config('auth.insights_allowed_emails', []), true);
    }

    private function allowedUser(?Authenticatable $user): ?Authenticatable
    {
        return $user && self::allows($user->email) ? $user : null;
    }

    public function retrieveByCredentials(#[SensitiveParameter] array $credentials): ?Authenticatable
    {
        return $this->allowedUser(parent::retrieveByCredentials($credentials));
    }

    public function retrieveById($identifier): ?Authenticatable
    {
        return $this->allowedUser(parent::retrieveById($identifier));
    }

    public function retrieveByToken($identifier, #[SensitiveParameter] $token): ?Authenticatable
    {
        return $this->allowedUser(parent::retrieveByToken($identifier, $token));
    }
}
