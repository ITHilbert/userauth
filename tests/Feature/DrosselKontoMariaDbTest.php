<?php

declare(strict_types=1);

namespace ITHilbert\UserAuth\Tests\Feature;

use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ITHilbert\UserAuth\Application\Auth\Contracts\KontoZurKennung;
use ITHilbert\UserAuth\Domain\Auth\AnmeldeModus;
use ITHilbert\UserAuth\Tests\Fixtures\User;
use ITHilbert\UserAuth\Tests\Support\DrosselHilfen;
use ITHilbert\UserAuth\Tests\Support\MariaDbVerbindung;
use ITHilbert\UserAuth\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Drosselung je Konto gegen MariaDB (#2608): `users` und `cache` liegen auf der Wegwerf-MariaDB, damit die Kollation
 * `utf8mb4_unicode_ci` Varianten der Kennung (U+200B, Akzent, Vollbreite, ß) demselben Konto zuordnet.
 * Die Paket-Migrationen laufen dort; nach jedem Test werden alle Tabellen der Wegwerf-DB gelöscht.
 */
final class DrosselKontoMariaDbTest extends TestCase
{
    use DrosselHilfen;
    use MariaDbVerbindung;

    private const VERBINDUNG = 'drossel_konto_mariadb';

    private const EMAIL = 'max@example.test';

    private const NAME = 'strasse';

    private bool $tabellenAngelegt = false;

    protected function setUp(): void
    {
        $url = $this->mariaDbUrl('#2608 AK1–AK3, AK6');

        parent::setUp();

        $this->mariaDbVerbindungAnlegen(self::VERBINDUNG, $url);
        $this->assertSame([], Schema::connection(self::VERBINDUNG)->getTableListing(), 'Keine Wegwerf-DB: Es gibt schon Tabellen.');
        $this->tabellenAngelegt = true;

        config()->set('database.default', self::VERBINDUNG);
        $this->artisan('migrate', ['--database' => self::VERBINDUNG])->assertSuccessful();
        Schema::create('cache', function ($t): void {
            $t->string('key')->primary();
            $t->mediumText('value');
            $t->bigInteger('expiration')->index();
        });
        $this->assertSame('utf8mb4_unicode_ci', DB::scalar(
            'select table_collation from information_schema.tables where table_schema = database() and table_name = ?', ['users']
        ));

        $this->cacheInDatenbank(self::VERBINDUNG);
        $this->grundeinstellung();
        $this->travelTo(now()->startOfSecond());
    }

    protected function tearDown(): void
    {
        if ($this->tabellenAngelegt) {
            config()->set('database.default', 'testing'); // Testbench rollt seine Laravel-Migrationen dort zurück.
            Schema::connection(self::VERBINDUNG)->dropAllTables();
            DB::purge(self::VERBINDUNG);
        }

        parent::tearDown();
    }

    /**
     * AK1 (#2608): Varianten der E-Mail zählen auf dasselbe Konto.
     */
    #[DataProvider('cacheOrte')]
    public function test_ak1_varianten_der_email_sperren_das_konto(string $cache): void
    {
        $this->cacheWaehlen($cache);
        $this->modus('email');

        $this->sperrtNachVarianten('email', [
            self::EMAIL."\u{200B}",
            "ma\u{200B}x@example.test",
            'máx@example.test',
            "\u{FF4D}ax@example.test",
            'max@exámple.test',
        ], [self::EMAIL]);
    }

    /**
     * AK2 (#2608): Varianten des Benutzernamens zählen auf dasselbe Konto.
     */
    #[DataProvider('cacheOrte')]
    public function test_ak2_varianten_des_benutzernamens_sperren_das_konto(string $cache): void
    {
        $this->cacheWaehlen($cache);
        $this->modus('benutzername');

        $this->sperrtNachVarianten('benutzername', [
            'straße',
            self::NAME."\u{200B}",
            "stra\u{200B}sse",
            'strásse',
            "\u{FF53}trasse",
        ], [self::NAME]);
    }

    /**
     * AK3 (#2608): Im Modus `beides` zählen Varianten von Benutzername und E-Mail auf dasselbe Konto.
     */
    #[DataProvider('cacheOrte')]
    public function test_ak3_varianten_von_benutzername_und_email_sperren_das_konto(string $cache): void
    {
        $this->cacheWaehlen($cache);
        $this->modus('beides');

        $this->sperrtNachVarianten('beides', [
            'straße',
            "stra\u{200B}sse",
            'máx@example.test',
            self::EMAIL."\u{200B}",
            "\u{FF4D}ax@example.test",
        ], [self::EMAIL, self::NAME]);
    }

    /**
     * AK6 (#2608): Ungültiges UTF-8 in der Kennung führt nicht zu einem 500.
     */
    #[DataProvider('modi')]
    public function test_ak6_ungueltiges_utf8_bricht_nicht_mit_500_ab(string $modus): void
    {
        $this->modus($modus);
        $this->konto(self::NAME, self::EMAIL);

        [$status, , $meldungen] = $this->versuch("max\xC3\x28@example.test", self::kennungsFeld($modus));

        $this->assertSame(302, $status);
        $this->assertArrayHasKey(self::kennungsFeld($modus), $meldungen, 'Validierungsfehler oder Fehlversuch an der Kennung');
    }

    /**
     * Die Sperre darf nicht davon abhängen, ob zufällig auch der Cache die Kollation der MariaDB hat
     * (Cache-Store `database` auf MariaDB oder ein Store ohne Kollation wie file/redis, hier `array`).
     *
     * @return array<string, array{string}>
     */
    public static function cacheOrte(): array
    {
        return ['cache auf mariadb' => ['database'], 'cache ohne kollation' => ['array']];
    }

    private function cacheWaehlen(string $store): void
    {
        if ($store === 'array') {
            config()->set('cache.default', 'array');
            $this->app['cache']->purge('array');
            $this->app->forgetInstance(RateLimiter::class);
        }
    }

    /**
     * 5 Fehlversuche mit Varianten, danach ist jede normale Kennung mit richtigem Passwort gesperrt.
     *
     * @param  list<string>  $varianten
     * @param  list<string>  $normal
     */
    private function sperrtNachVarianten(string $modus, array $varianten, array $normal): void
    {
        $id = $this->konto(self::NAME, self::EMAIL)->getKey();
        $feld = self::kennungsFeld($modus);

        // Gegenprobe Aufbau: Die Datenbank ordnet jede Variante dem Konto zu.
        foreach ($varianten as $variante) {
            $this->assertSame($id, app(KontoZurKennung::class)->finden(AnmeldeModus::from($modus), $variante), "Variante {$variante}");
        }

        foreach ($varianten as $variante) {
            [$status, , $meldungen] = $this->versuch($variante, $feld);
            $this->assertSame(302, $status);
            $this->assertNotSame([$this->sperrText()], $meldungen[$feld] ?? [], "Variante {$variante} ist ein gewöhnlicher Fehlversuch");
        }

        foreach ($normal as $kennung) {
            $this->neueSitzung();
            $this->withServerVariables(['REMOTE_ADDR' => self::IP]);
            $antwort = $this->anmelden($feld, $kennung, self::PW, json: true);

            $this->assertSame(429, $antwort->getStatusCode(), "6. Versuch mit {$kennung} und richtigem Passwort ist gesperrt");
            $this->assertSame([$this->sperrText()], $antwort->json('errors.'.$feld));
            $this->assertGuest();
        }

        // Gegenprobe: Das Passwort ist richtig, von einer anderen IP gelingt die Anmeldung.
        $this->neueSitzung();
        $this->withServerVariables(['REMOTE_ADDR' => $this->neueIp()]);
        $this->anmelden($feld, $normal[0])->assertRedirect('/');
        $this->assertAuthenticatedAs(User::query()->findOrFail($id));
    }

    private function sperrText(): string
    {
        return __('auth.throttle', ['seconds' => 60, 'minutes' => 1]);
    }
}
