<?php

namespace App\Support;

use App\Exceptions\PosException;
use App\Models\Device;
use App\Models\TvScreen;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Connects a TV without typing on it. The TV shows a short code and keeps a token that is good for nothing until a
 * manager enters that code on the website. Only the hash of the token is kept here.
 */
final class TvPairing
{
    public const MINUTES = 15;

    /** No letters or digits that look alike on a screen across the room. */
    private const LETTERS = 'ACDEFGHJKMNPQRTUVWXY34679';

    private const LENGTH = 6;

    /** @return array{code: string, token: string} */
    public static function start(string $name): array
    {
        $token = Str::random(64);
        do {
            $code = '';
            for ($i = 0; $i < self::LENGTH; $i++) {
                $code .= self::LETTERS[random_int(0, strlen(self::LETTERS) - 1)];
            }
        } while (! Cache::add(self::key($code), ['hash' => hash('sha256', $token), 'name' => $name], now()->addMinutes(self::MINUTES)));

        return ['code' => $code, 'token' => $token];
    }

    public static function connect(string $code, TvScreen $screen, User $user): Device
    {
        $waiting = Cache::pull(self::key(self::clean($code)));
        if ($waiting === null) {
            throw new PosException('No TV shows this code. Codes change every '.self::MINUTES.' minutes, so look at the TV again.', 'wrong_code');
        }

        return Device::create([
            'shop_id' => $screen->shop_id, 'tv_screen_id' => $screen->id, 'user_id' => $user->id, 'app' => Device::TV,
            'uuid' => (string) Str::uuid(), 'name' => $waiting['name'], 'token_hash' => $waiting['hash'],
        ]);
    }

    /** "k7q-f3m" is the same as "K7QF3M". */
    public static function clean(string $code): string
    {
        return preg_replace('/[^A-Z0-9]/', '', strtoupper($code));
    }

    private static function key(string $code): string
    {
        return "tv-code:{$code}";
    }
}
