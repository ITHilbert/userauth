<?php

declare(strict_types=1);

namespace ITHilbert\UserAuth\Tests\Feature\Passkey;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use ITHilbert\UserAuth\Tests\Fixtures\User;
use ITHilbert\UserAuth\Tests\Support\PasskeyTestHilfe;
use ITHilbert\UserAuth\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Zu große IDs an `POST /users/passkeys/reset/{id}` und `DELETE /passkey/{id}` ergeben 404 statt 500 (#2534).
 */
final class PasskeyIdGrenzeTest extends TestCase
{
    use PasskeyTestHilfe;
    use RefreshDatabase;

    private const ZU_GROSS = '99999999999999999999';

    private User $admin;

    private User $ziel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->passkeyAufbauen();
        $this->userEditRechtAnlegen();
        $this->admin = $this->nutzer(['email' => 'admin@firma.de', 'role_id' => 2]);
        [$this->ziel] = $this->nutzerMitPasskey(['email' => 'ziel@firma.de']);
    }

    /** @return array<string, array{0: string}> */
    public static function grenzwerte(): array
    {
        return [
            '18 Stellen' => ['999999999999999999'],
            'PHP_INT_MAX' => ['9223372036854775807'],
            'PHP_INT_MAX + 1' => ['9223372036854775808'],
            '20 Stellen' => [self::ZU_GROSS],
            'zu groß mit führenden Nullen' => ['00'.self::ZU_GROSS],
        ];
    }

    // AK1, Randfall 1
    #[DataProvider('grenzwerte')]
    public function test_ak1_zuruecksetzen_mit_zu_grosser_id_antwortet_404_und_loescht_nichts(string $id): void
    {
        $this->actingAs($this->admin)->post('/users/passkeys/reset/'.$id)->assertNotFound();

        $this->assertSame(1, $this->anzahlPasskeys());
    }

    // AK2, Randfall 1
    #[DataProvider('grenzwerte')]
    public function test_ak2_loeschen_mit_zu_grosser_id_antwortet_404_und_loescht_nichts(string $id): void
    {
        $this->actingAs($this->ziel)->delete('/passkey/'.$id)->assertNotFound();

        $this->assertSame(1, $this->anzahlPasskeys());
    }

    // AK3
    #[DataProvider('grenzwerte')]
    public function test_ak3_mit_fallback_route_des_hosts_antworten_beide_routen_404(string $id): void
    {
        Route::fallback(static fn (): string => 'Seite des Hosts');
        $this->get('/gibt-es-nicht')->assertOk()->assertSee('Seite des Hosts');

        $this->actingAs($this->admin)->post('/users/passkeys/reset/'.$id)->assertNotFound();
        $this->actingAs($this->ziel)->delete('/passkey/'.$id)->assertNotFound();

        $this->assertSame(1, $this->anzahlPasskeys());
    }

    // AK1, Randfall 2
    public function test_ak1_fuehrende_nullen_beim_zuruecksetzen_gelten_wie_bisher(): void
    {
        $id = (int) $this->ziel->getKey();

        $this->actingAs($this->admin)->post('/users/passkeys/reset/00'.$id)->assertRedirect(route('user.edit', $id));

        $this->assertSame(0, $this->anzahlPasskeys());
    }

    // AK2, Randfall 2
    public function test_ak2_viele_fuehrende_nullen_beim_loeschen_gelten_wie_bisher(): void
    {
        $id = (int) DB::table('user_passkeys')->value('id');

        $this->actingAs($this->ziel)->delete('/passkey/'.str_repeat('0', 25).$id)->assertRedirect(route('userauth.passkey.index'));

        $this->assertSame(0, $this->anzahlPasskeys());
    }

    // AK1, AK2: nur Nullen
    public function test_ak1_ak2_id_aus_nullen_antwortet_404(): void
    {
        $this->actingAs($this->admin)->post('/users/passkeys/reset/000')->assertNotFound();
        $this->actingAs($this->ziel)->delete('/passkey/000')->assertNotFound();

        $this->assertSame(1, $this->anzahlPasskeys());
    }

    // AK1, Randfall 3
    public function test_ak1_ohne_recht_user_edit_bleibt_es_bei_403(): void
    {
        config()->set('userauth.redirect_on_no_permission', '403');

        $this->actingAs($this->ziel)->post('/users/passkeys/reset/'.self::ZU_GROSS)->assertForbidden();

        $this->assertSame(1, $this->anzahlPasskeys());
    }

    // AK2, Randfall 4
    public function test_ak2_bei_ausgeschaltetem_passkey_bleibt_es_bei_404(): void
    {
        config()->set('userauth.passkey.enabled', false);

        $this->actingAs($this->ziel)->delete('/passkey/'.self::ZU_GROSS)->assertNotFound();

        $this->assertSame(1, $this->anzahlPasskeys());
    }
}
