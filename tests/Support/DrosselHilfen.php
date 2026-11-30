<?php

declare(strict_types=1);

namespace ITHilbert\UserAuth\Tests\Support;

use Illuminate\Cache\RateLimiter;

/**
 * Gemeinsame Hilfen der Tests zur Login-Drosselung mit Cache-Store `database` (#2609).
 */
trait DrosselHilfen
{
    use AnmeldungPerHilfen;

    protected const IP = '198.51.100.10';

    /**
     * Cache in der Datenbank verwenden. RateLimiter und Store werden neu aufgelöst, damit Präfix und Verbindung gelten.
     */
    protected function cacheInDatenbank(string $verbindung, string $praefix = 'test_'): void
    {
        config()->set('cache.default', 'database');
        config()->set('cache.prefix', $praefix);
        config()->set('cache.stores.database', [
            'driver' => 'database', 'table' => 'cache', 'connection' => $verbindung, 'lock_connection' => $verbindung,
        ]);
        $this->app['cache']->purge('database');
        $this->app->forgetInstance(RateLimiter::class);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function modi(): array
    {
        return ['email' => ['email'], 'benutzername' => ['benutzername'], 'beides' => ['beides']];
    }

    /**
     * Ein falscher Versuch über POST /login; gibt Status, Ziel und Meldungen zurück.
     *
     * @return array{int, string|null, array<string, list<string>>}
     */
    protected function versuch(string $kennung, string $feld = 'email', string $ip = self::IP): array
    {
        $this->neueSitzung();
        $this->withServerVariables(['REMOTE_ADDR' => $ip]);
        $antwort = $this->from('/login')->anmelden($feld, $kennung, 'falsch');

        return [$antwort->getStatusCode(), $antwort->headers->get('Location'), session('errors')?->getMessages() ?? []];
    }

    /**
     * @return list<array{int, string|null, array<string, list<string>>}>
     */
    protected function versuche(int $anzahl, string $kennung, string $feld = 'email', string $ip = self::IP): array
    {
        return array_map(fn (): array => $this->versuch($kennung, $feld, $ip), range(1, $anzahl));
    }

    /**
     * Ist die Kennung gesperrt? JSON, weil dort der Status 429 sichtbar ist; ein offener Versuch zählt mit.
     */
    protected function gesperrt(string $kennung, string $feld = 'email', string $ip = self::IP): bool
    {
        $this->neueSitzung();
        $this->withServerVariables(['REMOTE_ADDR' => $ip]);

        return $this->anmelden($feld, $kennung, 'falsch', json: true)->getStatusCode() === 429;
    }
}
