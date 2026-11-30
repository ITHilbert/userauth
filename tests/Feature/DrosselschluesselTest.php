<?php

declare(strict_types=1);

namespace ITHilbert\UserAuth\Tests\Feature;

use Illuminate\Cache\RateLimiter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use ITHilbert\UserAuth\Tests\Support\DrosselHilfen;
use ITHilbert\UserAuth\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Regression #2609: Die Login-Drosselung zählt auch Kennungen, deren Schlüssel nicht in die Cache-Tabelle passt.
 * SQLite prüft keine Spaltenlängen, darum CHECK; `insertOrIgnore` verwirft zu lange Schlüssel.
 */
final class DrosselschluesselTest extends TestCase
{
    use DrosselHilfen;
    use RefreshDatabase;

    private const PRAEFIX = 'test_';

    protected function setUp(): void
    {
        parent::setUp();

        $this->grundeinstellung();
        $this->benutzernameSpalteAnlegen();
        $this->travelTo(now()->startOfSecond());

        DB::statement('DROP TABLE IF EXISTS cache');
        DB::statement('CREATE TABLE cache (
            "key" VARCHAR(255) PRIMARY KEY CHECK (length("key") <= 255),
            value TEXT NOT NULL,
            expiration INTEGER NOT NULL
        )');
        $this->cacheInDatenbank('testing', self::PRAEFIX);
    }

    /**
     * @return list<string>
     */
    private function schluessel(): array
    {
        return DB::table('cache')->orderBy('key')->pluck('key')->map(fn ($k): string => (string) $k)->all();
    }

    /** Kennung, deren Cache-Eintrag `<Präfix><Kennung>|<IP>:timer` genau `$laenge` Zeichen hat. */
    private function kennungFuer(int $laenge, string $praefix = self::PRAEFIX): string
    {
        return str_repeat('k', $laenge - strlen($praefix.'|'.self::IP.':timer'));
    }

    /**
     * @param  list<string>  $schluessel
     */
    private function assertGehasht(array $schluessel, string $praefix = self::PRAEFIX): void
    {
        $this->assertCount(2, $schluessel, 'Zähler und Timer erwartet.');
        $this->assertMatchesRegularExpression('~^'.$praefix.'userauth-login:[0-9a-f]{64}$~', $schluessel[0]);
        $this->assertSame($schluessel[0].':timer', $schluessel[1]);
    }

    // ------------------------------------------------------------------- AK1

    #[DataProvider('modi')]
    public function test_ak1_lange_kennung_sperrt_wie_kurze(string $modus): void
    {
        $this->modus($modus);
        $feld = self::kennungsFeld($modus);

        $kurz = $this->versuche(6, 'unbekannt@example.test', $feld);
        $lang = $this->versuche(6, str_repeat('k', 300).'@example.test', $feld);

        $this->assertNotSame($kurz[4], $kurz[5], 'Der sechste Versuch ist gesperrt.');
        $this->assertSame($kurz, $lang);
        $this->assertTrue($this->gesperrt(str_repeat('k', 300).'@example.test', $feld));
    }

    // AK1, Randfall 4
    public function test_ak1_schreibweisen_einer_langen_kennung_teilen_einen_zaehler(): void
    {
        $rumpf = str_repeat('k', 300);
        foreach ([$rumpf.'a', strtoupper($rumpf).'A', '  '.$rumpf.'a ', $rumpf.'ä', $rumpf.'Ä'] as $kennung) {
            $this->assertFalse($this->gesperrt($kennung));
        }

        $this->assertTrue($this->gesperrt($rumpf.'a'));
        $this->assertGehasht($this->schluessel());
    }

    // AK1, Randfall 5
    public function test_ak1_andere_lange_kennung_oder_ip_hat_eigenen_zaehler(): void
    {
        $rumpf = str_repeat('k', 300);
        $this->versuche(5, $rumpf.'a');

        $this->assertTrue($this->gesperrt($rumpf.'a'));
        $this->assertFalse($this->gesperrt($rumpf.'b'));
        $this->assertFalse($this->gesperrt($rumpf.'a', ip: '198.51.100.11'));
    }

    // AK1, Randfall 6: langes Präfix, damit schon die Kennung eines echten Kontos gehasht wird
    public function test_ak1_erfolgreiche_anmeldung_leert_den_zaehler(): void
    {
        $praefix = str_repeat('p', 170);
        $this->cacheInDatenbank('testing', $praefix);
        $email = str_repeat('k', 60).'@example.test';
        $konto = $this->konto('kunde', $email);
        $this->versuche(4, $email);
        $this->assertGehasht($this->schluessel(), $praefix);

        $this->neueSitzung();
        $this->anmelden('email', $email)->assertRedirect('/');

        $this->assertAuthenticatedAs($konto);
        $this->assertSame([], $this->schluessel());
    }

    // ------------------------------------------------------------------- AK3

    // AK3
    public function test_ak3_passender_schluessel_bleibt_unveraendert(): void
    {
        $this->versuch(' Kunde@Example.test ');

        $erwartet = self::PRAEFIX.'kunde@example.test|'.self::IP;
        $this->assertSame([$erwartet, $erwartet.':timer'], $this->schluessel());
    }

    // AK3, Randfall 1
    public function test_ak3_255_zeichen_bleiben_unveraendert(): void
    {
        $kennung = $this->kennungFuer(255);
        $this->versuch($kennung);

        $erwartet = self::PRAEFIX.$kennung.'|'.self::IP;
        $this->assertSame([$erwartet, $erwartet.':timer'], $this->schluessel());
        $this->assertSame(255, strlen($this->schluessel()[1]));
    }

    // AK1, Randfall 1
    public function test_ak1_256_zeichen_werden_gehasht(): void
    {
        $this->versuch($this->kennungFuer(256));

        $this->assertGehasht($this->schluessel());
    }

    // AK1, AK3, Randfall 1: gezählt werden Zeichen, nicht Bytes
    public function test_ak1_ak3_grenze_zaehlt_zeichen(): void
    {
        $kennung = str_repeat('漢', strlen($this->kennungFuer(255)));
        $this->versuch($kennung);
        $this->assertContains(self::PRAEFIX.$kennung.'|'.self::IP, $this->schluessel());

        DB::table('cache')->delete();
        $this->versuch($kennung.'漢');
        $this->assertGehasht($this->schluessel());
    }

    // AK1, AK3, Randfall 2
    public function test_ak1_ak3_laengeres_praefix_hasht_frueher(): void
    {
        $praefix = str_repeat('p', 100);
        $this->cacheInDatenbank('testing', $praefix);

        $this->versuch($this->kennungFuer(255, $praefix));
        $this->assertSame(255, strlen($this->schluessel()[1]));

        DB::table('cache')->delete();
        $this->versuch($this->kennungFuer(256, $praefix));
        $this->assertGehasht($this->schluessel(), $praefix);
    }

    // AK1, Randfall 2: es zählt das Präfix des Stores aus `cache.limiter`, nicht das des Standard-Stores
    public function test_ak1_praefix_kommt_vom_store_des_limiters(): void
    {
        config()->set('cache.default', 'array');
        config()->set('cache.limiter', 'database');
        config()->set('cache.stores.database.prefix', str_repeat('p', 100));
        $this->app['cache']->purge('database');
        $this->app->forgetInstance(RateLimiter::class);

        $this->versuch($this->kennungFuer(256, str_repeat('p', 100)));

        $this->assertGehasht($this->schluessel(), str_repeat('p', 100));
    }

    // AK1, AK3, Randfall 3: `'` zählt als `&#039;` (6 Zeichen), so wie der RateLimiter den Schlüssel ablegt
    public function test_ak1_ak3_laenge_nach_bereinigung(): void
    {
        $this->versuch(str_repeat("'", 38));
        $erwartet = self::PRAEFIX.str_repeat('&#039;', 38).'|'.self::IP;
        $this->assertSame([$erwartet, $erwartet.':timer'], $this->schluessel());

        DB::table('cache')->delete();
        $this->versuch(str_repeat("'", 39));
        $this->assertGehasht($this->schluessel());
    }

    // AK3: ohne Präfix liefert der Store `null`, die Anmeldung darf daran nicht scheitern
    public function test_ak3_ohne_praefix(): void
    {
        config()->set('cache.prefix', null);
        $this->app['cache']->purge('database');
        $this->app->forgetInstance(RateLimiter::class);

        $this->versuch('kunde@example.test');

        $this->assertContains('kunde@example.test|'.self::IP, $this->schluessel());
    }

    // AK1, AK3, Randfall 3: `&` wird zu `a`, verlängert also nicht
    public function test_ak1_ak3_ersetzte_zeichen_verlaengern_nicht(): void
    {
        $this->versuch(str_repeat('&', strlen($this->kennungFuer(255))));

        $this->assertContains(self::PRAEFIX.str_replace('k', 'a', $this->kennungFuer(255)).'|'.self::IP, $this->schluessel());
    }
}
