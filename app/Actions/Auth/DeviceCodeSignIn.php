<?php

namespace App\Actions\Auth;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Sanctum\NewAccessToken;

/**
 * Signing in the `onedrop` command on a machine without a browser (WT-001: `onedrop login --device`), as OAuth's device
 * grant does (RFC 8628): the command shows a short code, the person enters it at /device in any browser where they're
 * signed in and allows it, and the command trades its own long code for the same kind of token the desktop app gets
 * (DESK-001), so the machine is a computer like any other.
 */
class DeviceCodeSignIn
{
    /** How long a code can wait to be entered and traded. */
    public const CODE_SECONDS = 600;

    /** How often the command may ask whether it was allowed, in seconds. */
    public const INTERVAL = 5;

    /** Letters that can't be mistaken for each other. */
    protected const ALPHABET = 'BCDFGHJKLMNPQRSTVWXZ';

    /**
     * A new pair of codes for a computer called $name.
     *
     * @return array{device_code: string, user_code: string, expires_in: int, interval: int}
     */
    public function start(string $name): array
    {
        $deviceCode = Str::random(48);
        $userCode = $this->userCode();

        Cache::put($this->deviceKey($deviceCode), ['user_code' => $userCode, 'name' => $name, 'user_id' => null, 'denied' => false], self::CODE_SECONDS);
        Cache::put($this->userKey($userCode), $deviceCode, self::CODE_SECONDS);

        return ['device_code' => $deviceCode, 'user_code' => $userCode, 'expires_in' => self::CODE_SECONDS, 'interval' => self::INTERVAL];
    }

    /**
     * The computer's name for a code someone typed, or null when it's unknown or expired.
     */
    public function pending(string $userCode): ?string
    {
        $grant = $this->grantFor($userCode);

        return $grant ? $grant[1]['name'] : null;
    }

    /**
     * Allow (or refuse) the computer that showed $userCode to sign in as $user. False when the code is unknown or expired.
     */
    public function decide(string $userCode, User $user, bool $allow): bool
    {
        $grant = $this->grantFor($userCode);

        if ($grant === null) {
            return false;
        }

        [$deviceCode, $data] = $grant;
        Cache::put($this->deviceKey($deviceCode), [...$data, 'user_id' => $allow ? $user->id : null, 'denied' => ! $allow], self::CODE_SECONDS);
        Cache::forget($this->userKey($data['user_code']));

        return true;
    }

    /**
     * The token, once allowed (once only); "pending" while it's waiting; "denied"; or "expired".
     */
    public function exchange(string $deviceCode): NewAccessToken|string
    {
        $data = $this->grant(Cache::get($this->deviceKey($deviceCode)));

        if ($data === null) {
            return 'expired';
        }

        if ($data['denied']) {
            Cache::forget($this->deviceKey($deviceCode));

            return 'denied';
        }

        if ($data['user_id'] === null) {
            return 'pending';
        }

        Cache::forget($this->deviceKey($deviceCode));
        $user = User::query()->whereKey($data['user_id'])->first();

        return $user ? $user->createToken($data['name'], [DesktopSignIn::ABILITY]) : 'expired';
    }

    /**
     * The code as people type it: letters only, any case, with or without the dash.
     */
    public static function normalise(string $userCode): string
    {
        $letters = strtoupper((string) preg_replace('/[^A-Za-z]/', '', $userCode));

        return strlen($letters) === 8 ? substr($letters, 0, 4).'-'.substr($letters, 4) : $letters;
    }

    /**
     * @return array{0: string, 1: array{user_code: string, name: string, user_id: ?int, denied: bool}}|null
     */
    protected function grantFor(string $userCode): ?array
    {
        $deviceCode = Cache::get($this->userKey(self::normalise($userCode)));
        $data = is_string($deviceCode) ? $this->grant(Cache::get($this->deviceKey($deviceCode))) : null;

        return $data ? [$deviceCode, $data] : null;
    }

    /**
     * A grant as it was cached, or null when there's none (or it isn't one).
     *
     * @return array{user_code: string, name: string, user_id: ?int, denied: bool}|null
     */
    protected function grant(mixed $data): ?array
    {
        if (! is_array($data) || ! is_string($data['user_code'] ?? null) || ! is_string($data['name'] ?? null)) {
            return null;
        }

        return [
            'user_code' => $data['user_code'],
            'name' => $data['name'],
            'user_id' => is_int($data['user_id'] ?? null) ? $data['user_id'] : null,
            'denied' => ($data['denied'] ?? false) === true,
        ];
    }

    protected function userCode(): string
    {
        $letters = '';

        for ($i = 0; $i < 8; $i++) {
            $letters .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return substr($letters, 0, 4).'-'.substr($letters, 4);
    }

    protected function deviceKey(string $deviceCode): string
    {
        return 'device-code:'.hash('sha256', $deviceCode);
    }

    protected function userKey(string $userCode): string
    {
        return 'device-user-code:'.$userCode;
    }
}
