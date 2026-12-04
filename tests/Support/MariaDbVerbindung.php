<?php

declare(strict_types=1);

namespace ITHilbert\UserAuth\Tests\Support;

use Illuminate\Support\Facades\DB;

/**
 * Verbindung zu einer Wegwerf-MariaDB für Tests (#2609, #2608).
 *
 * Ohne Vorgabe startet die Testklasse eine eigene Instanz ({@see WegwerfMariaDb}) und räumt sie nach der Klasse ab;
 * übersprungen wird nur, wenn `mariadbd` fehlt. Ersatzweise eine Wegwerf-DB (Name endet auf `_test`) vorgeben:
 * `USERAUTH_TEST_MARIADB_URL=mariadb://root@127.0.0.1:33999/userauth_test`.
 */
trait MariaDbVerbindung
{
    private static ?WegwerfMariaDb $server = null;

    /**
     * Vor `parent::setUp()` aufrufen: URL der Wegwerf-DB, sonst wird der Test übersprungen.
     */
    protected function mariaDbUrl(string $ak): string
    {
        $url = (string) getenv('USERAUTH_TEST_MARIADB_URL');
        if ($url === '' && ! WegwerfMariaDb::verfuegbar()) {
            $this->markTestSkipped("Kein mariadbd installiert und USERAUTH_TEST_MARIADB_URL nicht gesetzt: {$ak} ist hier nicht nachgewiesen.");
        }

        return $url !== '' ? $url : (self::$server ??= WegwerfMariaDb::starten())->url;
    }

    protected function mariaDbVerbindungAnlegen(string $verbindung, string $url): void
    {
        config()->set('database.connections.'.$verbindung, [
            'driver' => 'mariadb', 'url' => $url, 'prefix' => '', 'strict' => true,
            'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
        ]);
        $this->wegwerfDbVerlangen($verbindung);
    }

    /** Geprüft wird der aufgelöste Name: Query-Parameter der URL (`?database=`) überschreiben den Pfad. */
    private function wegwerfDbVerlangen(string $verbindung): void
    {
        $db = DB::connection($verbindung);

        $this->assertStringEndsWith('_test', $db->getDatabaseName(), 'Keine Wegwerf-DB: Der Name muss auf `_test` enden.');
        $this->assertSame($db->getDatabaseName(), $db->scalar('select database()'), 'Verbunden ist eine andere Datenbank.');
        $this->assertStringContainsString('MariaDB', (string) $db->scalar('select version()'), 'Der Server ist keine MariaDB.');
    }

    public static function tearDownAfterClass(): void
    {
        self::$server?->stoppen();
        self::$server = null;

        parent::tearDownAfterClass();
    }
}
