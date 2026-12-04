<?php

declare(strict_types=1);

namespace ITHilbert\UserAuth\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use ITHilbert\UserAuth\Tests\Support\DrosselHilfen;
use ITHilbert\UserAuth\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Drosselung je Konto (#2608) ohne MariaDB: Leeren nach erfolgreicher Anmeldung (AK4) und Kennungen ohne
 * eindeutiges Konto (AK5). Die Varianten über die Kollation prüft DrosselKontoMariaDbTest.
 */
final class DrosselKontoTest extends TestCase
{
    use DrosselHilfen;
    use RefreshDatabase;

    private const EMAIL = 'max@example.test';

    private const NAME = 'strasse';

    protected function setUp(): void
    {
        parent::setUp();

        $this->grundeinstellung();
        $this->benutzernameSpalteAnlegen();
        $this->travelTo(now()->startOfSecond());
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function anmeldewege(): array
    {
        return [
            'email' => ['email', self::EMAIL, self::EMAIL],
            'benutzername' => ['benutzername', self::NAME, self::NAME],
            'beides gleiche kennung' => ['beides', self::NAME, self::NAME],
            'beides falsch per benutzername, richtig per email' => ['beides', self::NAME, self::EMAIL],
        ];
    }

    /**
     * AK4 (#2608): Nach erfolgreicher Anmeldung ist der Zähler des Kontos für diese IP leer, auch wenn die
     * Fehlversuche mit einer anderen Kennung desselben Kontos kamen.
     */
    #[DataProvider('anmeldewege')]
    public function test_ak4_erfolgreiche_anmeldung_leert_den_zaehler_des_kontos(string $modus, string $falsch, string $richtig): void
    {
        $this->modus($modus);
        $feld = self::kennungsFeld($modus);
        $this->konto(self::NAME, self::EMAIL);
        $fehlversuch = $this->versuch('niemand@example.test', $feld)[2];

        $this->versuche(4, $falsch, $feld);
        $this->neueSitzung();
        $this->withServerVariables(['REMOTE_ADDR' => self::IP]);
        $this->anmelden($feld, $richtig)->assertRedirect('/');
        $this->assertAuthenticated();

        foreach ($this->versuche(5, $falsch, $feld) as $i => [$status, , $meldungen]) {
            $this->assertSame([302, $fehlversuch], [$status, $meldungen], 'Versuch '.($i + 1).' nach der Anmeldung ist ein gewöhnlicher Fehlversuch');
        }
        // Gegenprobe: Der Zähler läuft danach wieder.
        $this->assertTrue($this->gesperrt($falsch, $feld));
    }

    /**
     * AK5 (#2608): Unbekannte Kennung wird je Kennung und IP gedrosselt, mit denselben Antworten wie ein Konto.
     */
    #[DataProvider('modi')]
    public function test_ak5_unbekannte_kennung_zaehlt_je_kennung_mit_gleichen_antworten(string $modus): void
    {
        $this->modus($modus);
        $feld = self::kennungsFeld($modus);
        $this->konto(self::NAME, self::EMAIL);
        $bekannt = $modus === 'email' ? self::EMAIL : self::NAME;

        $unbekannt = $this->versuche(6, 'unbekannt@example.test', $feld);
        $konto = $this->versuche(6, $bekannt, $feld);

        $this->assertNotSame($unbekannt[4], $unbekannt[5], 'Der sechste Versuch ist gesperrt.');
        $this->assertSame($konto, $unbekannt, 'keine Kontenaufzählung');
        $this->assertFalse($this->gesperrt('anders@example.test', $feld), 'je Kennung, nicht je IP');
        $this->assertFalse($this->gesperrt('unbekannt@example.test', $feld, $this->neueIp()), 'je IP');
    }

    /**
     * AK5 (#2608), Randfall: Eine E-Mail mehrerer Konten hat kein eindeutiges Konto und wird je Kennung gedrosselt.
     */
    public function test_ak5_mehrdeutige_email_zaehlt_je_kennung(): void
    {
        $this->emailIndexEntfernen();
        $this->konto('erster', self::EMAIL);
        $this->konto('zweiter', self::EMAIL);

        $antworten = $this->versuche(6, self::EMAIL);

        $this->assertNotSame($antworten[4], $antworten[5], 'Der sechste Versuch ist gesperrt.');
        $this->assertTrue($this->gesperrt(self::EMAIL));
        $this->assertFalse($this->gesperrt('anders@example.test'));
    }
}
