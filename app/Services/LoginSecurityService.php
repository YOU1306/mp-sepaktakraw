<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class LoginSecurityService
{
    private const STATE_TTL_SECONDS = 86400;

    public function authenticate(Request $request): ?User
    {
        $userId = mb_strtoupper(trim((string) $request->input('user_id')));
        $key = $this->key($userId, (string) $request->ip());
        $state = $this->state($key);

        if (($state['locked_until'] ?? 0) > now()->timestamp) {
            return null;
        }

        $user = User::query()->where('user_id', $userId)->first();
        $valid = $user instanceof User
            && $user->isActive()
            && Hash::check((string) $request->input('password'), $user->password);

        if (! $valid) {
            $this->recordFailure($key, $state);

            return null;
        }

        Cache::forget($key);

        if (Hash::needsRehash($user->password)) {
            $user->forceFill([
                'password' => Hash::make((string) $request->input('password')),
            ])->save();
        }

        return $user;
    }

    public function clearForUser(string $userId): void
    {
        $userId = mb_strtoupper(trim($userId));

        Cache::forever($this->versionKey($userId), (string) Str::uuid());
    }

    /**
     * @param  array{attempts?: int, locked_until?: int}  $state
     */
    protected function recordFailure(string $key, array $state): void
    {
        $attempts = ((int) ($state['attempts'] ?? 0)) + 1;
        $lockSeconds = match (true) {
            $attempts >= 15 => 86400,
            $attempts >= 10 => 3600,
            $attempts >= 5 => 900,
            default => 0,
        };

        Cache::put($key, [
            'attempts' => $attempts,
            'locked_until' => $lockSeconds > 0 ? now()->addSeconds($lockSeconds)->timestamp : 0,
        ], self::STATE_TTL_SECONDS);
    }

    /**
     * @return array{attempts?: int, locked_until?: int}
     */
    protected function state(string $key): array
    {
        $state = Cache::get($key, []);

        return is_array($state) ? $state : [];
    }

    protected function key(string $userId, string $ip): string
    {
        $version = (string) Cache::get($this->versionKey($userId), 'initial');

        return 'login-security:'.hash_hmac(
            'sha256',
            $userId.'|'.$ip.'|'.$version,
            (string) config('app.key'),
        );
    }

    protected function versionKey(string $userId): string
    {
        return 'login-security-version:'.hash_hmac(
            'sha256',
            $userId,
            (string) config('app.key'),
        );
    }
}
