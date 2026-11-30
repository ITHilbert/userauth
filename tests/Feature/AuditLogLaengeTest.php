<?php

declare(strict_types=1);

namespace ITHilbert\UserAuth\Tests\Feature;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use ITHilbert\UserAuth\Domain\Benutzer\Events\BenutzerEndgueltigGeloescht;
use ITHilbert\UserAuth\Domain\Benutzer\Events\BenutzerReaktiviert;
use ITHilbert\UserAuth\Domain\Passkey\Events\PasskeysZurueckgesetzt;
use ITHilbert\UserAuth\Domain\SocialLogin\Events\SocialAccountLinked;
use ITHilbert\UserAuth\Domain\SocialLogin\Events\SocialAccountUnlinked;
use ITHilbert\UserAuth\Domain\SocialLogin\SocialProvider;
use ITHilbert\UserAuth\Entities\UserAuthAuditLog;
use ITHilbert\UserAuth\Listeners\LogGeloeschteEmailAufloesung;
use ITHilbert\UserAuth\Listeners\LogPasskeyChange;
use ITHilbert\UserAuth\Listeners\LogSocialAccountChange;
use ITHilbert\UserAuth\Tests\Support\AnmeldungPerHilfen;
use ITHilbert\UserAuth\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Regression #2580: zu lange oder ungültig kodierte Werte dürfen weder den Audit-Eintrag noch die Anfrage scheitern lassen.
 * SQLite prüft keine Spaltenlängen, darum CHECK-Bedingungen (`length()` zählt Zeichen).
 */
final class AuditLogLaengeTest extends TestCase
{
    use AnmeldungPerHilfen;
    use RefreshDatabase;

    private const KONTO_EMAIL = 'kunde@example.test';

    protected function setUp(): void
    {
        parent::setUp();

        $this->grundeinstellung();
        $this->benutzernameSpalteAnlegen();

        DB::statement('DROP TABLE IF EXISTS user_auth_audit_logs');
        DB::statement('CREATE TABLE user_auth_audit_logs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NULL,
            email VARCHAR(255) NULL CHECK (length(email) <= 255),
            event VARCHAR(255) NOT NULL,
            ip_address VARCHAR(45) NULL,
            user_agent VARCHAR(255) NULL CHECK (length(user_agent) <= 255),
            created_at DATETIME NULL,
            updated_at DATETIME NULL
        )');

        config()->set('userauth.audit_log_enabled', true);
    }

    protected function tearDown(): void
    {
        Model::shouldBeStrict(false);

        parent::tearDown();
    }

    private function langerAgent(): string
    {
        return 'Agent/'.str_repeat('x', 500);
    }

    private function eintrag(string $event): UserAuthAuditLog
    {
        $eintraege = UserAuthAuditLog::where('event', $event)->get();
        $this->assertCount(1, $eintraege, "Genau ein Eintrag „{$event}“ erwartet.");

        return $eintraege->first();
    }

    /**
     * Gescheiterte Anmeldung wie im Browser; gibt Status, Ziel und Meldungen zurück.
     *
     * @return array{int, string|null, array<string, list<string>>}
     */
    private function scheitern(string $feld, string $kennung, string $agent): array
    {
        $this->neueSitzung();
        $this->withServerVariables(['REMOTE_ADDR' => $this->neueIp(), 'HTTP_USER_AGENT' => $agent]);
        $antwort = $this->from('/login')->anmelden($feld, $kennung, 'falsch');
        $antwort->assertSessionHasErrors($feld);

        return [$antwort->getStatusCode(), $antwort->headers->get('Location'), session('errors')->getMessages()];
    }

    private function speichern(?string $agent, ?string $email = self::KONTO_EMAIL): UserAuthAuditLog
    {
        return UserAuthAuditLog::create(['event' => 'failed', 'email' => $email, 'user_agent' => $agent])->fresh();
    }

    // ------------------------------------------------------------------- AK1

    public function test_ak1_gescheiterte_anmeldung_steht_mit_gekuerztem_user_agent_im_log_und_antwortet_wie_sonst(): void
    {
        $this->konto('kunde', self::KONTO_EMAIL);

        $kurz = $this->scheitern('email', self::KONTO_EMAIL, 'Kurz/1.0');
        UserAuthAuditLog::query()->delete();
        $lang = $this->scheitern('email', self::KONTO_EMAIL, $this->langerAgent());

        $this->assertSame($kurz, $lang);
        $log = $this->eintrag('failed');
        $this->assertSame(substr($this->langerAgent(), 0, 255), $log->user_agent);
        $this->assertSame(self::KONTO_EMAIL, $log->email);
    }

    // ------------------------------------------------------------------- AK2

    public function test_ak2_gelungene_anmeldung_steht_im_log(): void
    {
        $konto = $this->konto('kunde', self::KONTO_EMAIL);
        $this->withServerVariables(['REMOTE_ADDR' => $this->neueIp(), 'HTTP_USER_AGENT' => $this->langerAgent()]);

        $this->anmelden('email', self::KONTO_EMAIL)->assertRedirect('/');

        $this->assertAuthenticatedAs($konto);
        $this->assertSame(substr($this->langerAgent(), 0, 255), $this->eintrag('login')->user_agent);
    }

    /**
     * @return array<string, array{class-string, object, string}>
     */
    public static function kontoEreignisse(): array
    {
        $dienst = SocialProvider::cases()[0];

        return [
            'Passkeys zurückgesetzt' => [LogPasskeyChange::class, new PasskeysZurueckgesetzt(7, self::KONTO_EMAIL, 2), 'passkeys_reset'],
            'Social-Konto verknüpft' => [LogSocialAccountChange::class, new SocialAccountLinked(7, self::KONTO_EMAIL, $dienst), 'social_linked'],
            'Social-Konto gelöst' => [LogSocialAccountChange::class, new SocialAccountUnlinked(7, self::KONTO_EMAIL, $dienst), 'social_unlinked'],
            'Konto wiederhergestellt' => [LogGeloeschteEmailAufloesung::class, new BenutzerReaktiviert(7, self::KONTO_EMAIL), 'user_reactivated'],
            'Konto endgültig gelöscht' => [LogGeloeschteEmailAufloesung::class, new BenutzerEndgueltigGeloescht(7, self::KONTO_EMAIL), 'user_purged'],
        ];
    }

    /**
     * @param  class-string  $listener
     */
    #[DataProvider('kontoEreignisse')]
    public function test_ak2_kontoereignis_steht_im_log(string $listener, object $ereignis, string $event): void
    {
        $request = Request::create('/', 'POST', server: ['HTTP_USER_AGENT' => $this->langerAgent()]);

        (new $listener($request))->handle($ereignis);

        $log = $this->eintrag($event);
        $this->assertSame(substr($this->langerAgent(), 0, 255), $log->user_agent);
        $this->assertSame(self::KONTO_EMAIL, $log->email);
    }

    // ------------------------------------------------------------------- AK3

    /**
     * @return array<string, array{string}>
     */
    public static function modi(): array
    {
        return ['email' => ['email'], 'benutzername' => ['benutzername'], 'beides' => ['beides']];
    }

    #[DataProvider('modi')]
    public function test_ak3_zu_lange_kennung_ergibt_die_uebliche_meldung_und_den_eintrag(string $modus): void
    {
        $this->modus($modus);
        $feld = self::kennungsFeld($modus);
        $kennung = str_repeat('k', 300).'@example.test';

        $kurz = $this->scheitern($feld, 'unbekannt@example.test', 'Kurz/1.0');
        UserAuthAuditLog::query()->delete();
        $lang = $this->scheitern($feld, $kennung, 'Kurz/1.0');

        $this->assertSame($kurz, $lang);
        $this->assertSame(substr($kennung, 0, 255), $this->eintrag('failed')->email);
    }

    // ------------------------------------------------------------ Randfälle

    /**
     * AK1, Randfälle 1, 2
     *
     * @return array<string, array{string, string}>
     */
    public static function grenzwerte(): array
    {
        return [
            '255 Zeichen' => [str_repeat('a', 255), str_repeat('a', 255)],
            '256 Zeichen' => [str_repeat('a', 256), str_repeat('a', 255)],
            '255 Emojis' => [str_repeat('😀', 255), str_repeat('😀', 255)],
            'Umlaut an der Grenze' => [str_repeat('a', 254).'äb', str_repeat('a', 254).'ä'],
            // doppelt breite Zeichen: gezählt werden Zeichen, nicht Anzeigebreite
            '300 breite Zeichen' => [str_repeat('漢', 300), str_repeat('漢', 255)],
        ];
    }

    #[DataProvider('grenzwerte')]
    public function test_ak1_ak3_grenze_zaehlt_zeichen(string $wert, string $erwartet): void
    {
        $log = $this->speichern($wert, $wert);

        $this->assertSame($erwartet, $log->user_agent);
        $this->assertSame($erwartet, $log->email);
    }

    /**
     * AK1, AK3, Randfall 3
     *
     * @return array<string, array{string}>
     */
    public static function ungueltigesUtf8(): array
    {
        return ['kurz' => ["Agent\xFF\xFE"], 'lang' => [str_repeat("\xFF", 300)]];
    }

    #[DataProvider('ungueltigesUtf8')]
    public function test_ak1_ak3_ungueltiges_utf8_wird_ersetzt(string $wert): void
    {
        $this->scheitern('email', $wert, $wert);

        $log = $this->eintrag('failed');
        foreach ([$log->user_agent, $log->email] as $gespeichert) {
            $this->assertNotSame('', (string) $gespeichert);
            $this->assertTrue(mb_check_encoding($gespeichert, 'UTF-8'));
            $this->assertLessThanOrEqual(255, mb_strlen($gespeichert, 'UTF-8'));
        }
    }

    // AK1, AK3, Randfall 4
    public function test_ak1_ak3_null_bleibt_null(): void
    {
        $log = $this->speichern(null, null);

        $this->assertNull($log->user_agent);
        $this->assertNull($log->email);
    }

    // AK1, Randfall 5
    public function test_ak1_ohne_audit_log_kein_eintrag_und_gleiche_antwort(): void
    {
        $an = $this->scheitern('email', self::KONTO_EMAIL, 'Kurz/1.0');
        UserAuthAuditLog::query()->delete();
        config()->set('userauth.audit_log_enabled', false);

        $aus = $this->scheitern('email', self::KONTO_EMAIL, $this->langerAgent());

        $this->assertSame($an, $aus);
        $this->assertSame(0, UserAuthAuditLog::count());
    }

    // AK1, AK3, Randfall 6 (#1588)
    public function test_ak1_ak3_strict_modus_wirft_nicht(): void
    {
        Model::shouldBeStrict();

        $log = $this->speichern($this->langerAgent(), str_repeat('k', 300));

        $this->assertSame(255, mb_strlen($log->user_agent));
        $this->assertSame(255, mb_strlen($log->email));
    }
}
