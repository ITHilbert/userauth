<?php

declare(strict_types=1);

namespace ITHilbert\UserAuth\Traits\Auth;

use Illuminate\Auth\Events\Lockout;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

trait ThrottlesLogins
{
    /** Länge der Spalte `key` der Cache-Tabelle in Zeichen. */
    private const int CACHE_SCHLUESSEL_MAX = 255;

    /**
     * Determine if the user has too many failed login attempts.
     *
     * @return bool
     */
    protected function hasTooManyLoginAttempts(Request $request)
    {
        return $this->limiter()->tooManyAttempts(
            $this->throttleKey($request), $this->maxAttempts()
        );
    }

    /**
     * Increment the login attempts for the user.
     *
     * @return void
     */
    protected function incrementLoginAttempts(Request $request)
    {
        $this->limiter()->hit(
            $this->throttleKey($request), $this->decayMinutes() * 60
        );
    }

    /**
     * Redirect the user after determining they are locked out.
     *
     * @return void
     *
     * @throws ValidationException
     */
    protected function sendLockoutResponse(Request $request)
    {
        $seconds = $this->limiter()->availableIn(
            $this->throttleKey($request)
        );

        throw ValidationException::withMessages([
            $this->username() => [Lang::get('auth.throttle', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ])],
        ])->status(Response::HTTP_TOO_MANY_REQUESTS);
    }

    /**
     * Clear the login locks for the given user credentials.
     *
     * @return void
     */
    protected function clearLoginAttempts(Request $request)
    {
        $this->limiter()->clear($this->throttleKey($request));
    }

    /**
     * Fire an event when a lockout occurs.
     *
     * @return void
     */
    protected function fireLockoutEvent(Request $request)
    {
        event(new Lockout($request));
    }

    /**
     * Drosselschlüssel aus Kennung (kleingeschrieben, um Randleerzeichen bereinigt) und IP.
     *
     * Passt er mit Präfix und `:timer` nicht in die Cache-Tabelle, steht stattdessen ein Hash darin (#2609).
     * Nur dann: Die Kollation der Datenbank setzt Schreibvarianten gleich, ein Hash gäbe jeder einen eigenen Zähler.
     *
     * @return string
     */
    protected function throttleKey(Request $request)
    {
        $schluessel = Str::lower(trim((string) $request->input($this->username()))).'|'.$request->ip();
        $bereinigt = $this->limiter()->cleanRateLimiterKey($schluessel);

        // So legt der RateLimiter den längeren seiner beiden Einträge ab.
        $eintrag = $this->cachePraefixDerDrosselung().$bereinigt.':timer';

        return mb_strlen($eintrag, 'UTF-8') <= self::CACHE_SCHLUESSEL_MAX
            ? $schluessel
            : 'userauth-login:'.hash('sha256', $bereinigt);
    }

    /**
     * Präfix des Stores, in dem der RateLimiter zählt. Bei `failover` kann jeder der Stores schreiben,
     * dort zählt das längste Präfix.
     */
    private function cachePraefixDerDrosselung(): string
    {
        $store = (string) (config('cache.limiter') ?? config('cache.default'));

        return config("cache.stores.{$store}.driver") === 'failover'
            ? $this->laengstesPraefix($store)
            : (string) Cache::store($store)->getStore()->getPrefix();
    }

    /**
     * Aus der Konfiguration statt aus den Stores: Ein ausgefallener Store soll die Anmeldung nicht stören.
     */
    private function laengstesPraefix(string $failover): string
    {
        $laengstes = '';

        foreach ((array) config("cache.stores.{$failover}.stores", []) as $store) {
            $praefix = config("cache.stores.{$store}.driver") === 'failover'
                ? $this->laengstesPraefix((string) $store)
                : (string) (config("cache.stores.{$store}.prefix") ?? config('cache.prefix'));

            if (mb_strlen($praefix, 'UTF-8') > mb_strlen($laengstes, 'UTF-8')) {
                $laengstes = $praefix;
            }
        }

        return $laengstes;
    }

    /**
     * Get the rate limiter instance.
     *
     * @return RateLimiter
     */
    protected function limiter()
    {
        return app(RateLimiter::class);
    }

    /**
     * Get the maximum number of attempts to allow.
     *
     * @return int
     */
    public function maxAttempts()
    {
        return property_exists($this, 'maxAttempts') ? $this->maxAttempts : 5;
    }

    /**
     * Get the number of minutes to throttle for.
     *
     * @return int
     */
    public function decayMinutes()
    {
        return property_exists($this, 'decayMinutes') ? $this->decayMinutes : 1;
    }
}
