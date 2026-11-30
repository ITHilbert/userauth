<?php

declare(strict_types=1);

namespace ITHilbert\UserAuth\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ITHilbert\UserAuth\Tests\Support\DrosselHilfen;
use ITHilbert\UserAuth\Tests\Support\WegwerfMariaDb;
use ITHilbert\UserAuth\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * AK2 (#2609): AK1 gegen eine echte MariaDB als Cache-Store. Ohne Vorgabe startet der Test eine eigene Instanz und
 * räumt sie wieder ab; übersprungen wird er nur, wenn `mariadbd` fehlt. Ersatzweise eine Wegwerf-DB (Name endet auf
 * `_test`) vorgeben, dort wird die Tabelle `cache` angelegt und gelöscht:
 * `USERAUTH_TEST_MARIADB_URL=mariadb://root@127.0.0.1:33999/userauth_test`.
 */
final class DrosselschluesselMariaDbTest extends TestCase
{
    use DrosselHilfen;
    use RefreshDatabase;

    private const VERBINDUNG = 'drossel_mariadb';

    private static ?WegwerfMariaDb $server = null;

    private bool $tabelleAngelegt = false;

    protected function setUp(): void
    {
        $url = (string) getenv('USERAUTH_TEST_MARIADB_URL');
        if ($url === '' && ! WegwerfMariaDb::verfuegbar()) {
            $this->markTestSkipped('Kein mariadbd installiert und USERAUTH_TEST_MARIADB_URL nicht gesetzt: AK2 ist hier nicht nachgewiesen.');
        }
        if ($url === '') {
            $url = (self::$server ??= WegwerfMariaDb::starten())->url;
        }

        parent::setUp();

        $this->grundeinstellung();
        $this->benutzernameSpalteAnlegen();
        $this->travelTo(now()->startOfSecond());

        config()->set('database.connections.'.self::VERBINDUNG, [
            'driver' => 'mariadb', 'url' => $url, 'prefix' => '', 'strict' => true,
            'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
        ]);
        $this->wegwerfDbVerlangen();
        $this->assertFalse(Schema::connection(self::VERBINDUNG)->hasTable('cache'), 'Keine Wegwerf-DB: Tabelle `cache` ist schon da.');
        $this->tabelleAngelegt = true;
        Schema::connection(self::VERBINDUNG)->create('cache', function ($t): void {
            $t->string('key')->primary();
            $t->mediumText('value');
            $t->bigInteger('expiration')->index();
        });
        $this->cacheInDatenbank(self::VERBINDUNG);
    }

    public static function tearDownAfterClass(): void
    {
        self::$server?->stoppen();
        self::$server = null;

        parent::tearDownAfterClass();
    }

    /** Geprüft wird der aufgelöste Name: Query-Parameter der URL (`?database=`) überschreiben den Pfad. */
    private function wegwerfDbVerlangen(): void
    {
        $verbindung = DB::connection(self::VERBINDUNG);

        $this->assertStringEndsWith('_test', $verbindung->getDatabaseName(), 'Keine Wegwerf-DB: Der Name muss auf `_test` enden.');
        $this->assertSame($verbindung->getDatabaseName(), $verbindung->scalar('select database()'), 'Verbunden ist eine andere Datenbank.');
        $this->assertStringContainsString('MariaDB', (string) $verbindung->scalar('select version()'), 'Der Server ist keine MariaDB.');
    }

    protected function tearDown(): void
    {
        if ($this->tabelleAngelegt) {
            Schema::connection(self::VERBINDUNG)->dropIfExists('cache');
            DB::purge(self::VERBINDUNG);
        }

        parent::tearDown();
    }

    #[DataProvider('modi')]
    public function test_ak2_lange_kennung_sperrt_in_mariadb_wie_kurze(string $modus): void
    {
        $this->modus($modus);
        $feld = self::kennungsFeld($modus);
        $lang = str_repeat('k', 300).'@example.test';

        $kurzeAntworten = $this->versuche(6, 'unbekannt@example.test', $feld);
        $langeAntworten = $this->versuche(6, $lang, $feld);

        $this->assertNotSame($kurzeAntworten[4], $kurzeAntworten[5], 'Der sechste Versuch ist gesperrt.');
        $this->assertSame($kurzeAntworten, $langeAntworten);
        $this->assertTrue($this->gesperrt($lang, $feld));
        $this->assertSame(4, DB::connection(self::VERBINDUNG)->table('cache')->count(), 'je Kennung Zähler und Timer');
    }

    // AK2, Randfall 5
    public function test_ak2_lange_kennungen_werden_in_mariadb_getrennt_gezaehlt(): void
    {
        $rumpf = str_repeat('k', 300);
        $this->versuche(5, $rumpf.'a');

        $this->assertTrue($this->gesperrt($rumpf.'a'));
        $this->assertFalse($this->gesperrt($rumpf.'b'));
    }
}
