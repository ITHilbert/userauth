<?php

declare(strict_types=1);

namespace ITHilbert\UserAuth\Tests\Feature;

use Illuminate\Cache\RateLimiter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use ITHilbert\UserAuth\Tests\Support\DrosselHilfen;
use ITHilbert\UserAuth\Tests\TestCase;

/**
 * AK1, AK3, Randfall 2 (#2609): Bei `failover` bestimmt das längste Präfix der Stores, wann gehasht wird.
 */
final class DrosselschluesselFailoverTest extends TestCase
{
    use DrosselHilfen;
    use RefreshDatabase;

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
        $this->cacheInDatenbank('testing', 'p_');
        config()->set('cache.stores.database.prefix', str_repeat('p', 100));
    }

    /**
     * @param  list<string>  $stores
     */
    private function failover(array $stores): void
    {
        config()->set('cache.stores.ausfall', ['driver' => 'failover', 'stores' => $stores]);
        config()->set('cache.limiter', 'ausfall');
        foreach (['ausfall', 'database', 'array'] as $store) {
            $this->app['cache']->purge($store);
        }
        $this->app->forgetInstance(RateLimiter::class);
    }

    /** Kennung, deren Cache-Eintrag im Store `database` genau `$laenge` Zeichen hat. */
    private function kennungFuer(int $laenge): string
    {
        return str_repeat('k', $laenge - 100 - strlen('|'.self::IP.':timer'));
    }

    private function gehasht(string $kennung): string
    {
        return 'userauth-login:'.hash('sha256', $kennung.'|'.self::IP);
    }

    // AK1: Der erste Store antwortet und hat das kurze Präfix, der nachrangige könnte den Schlüssel nicht ablegen.
    public function test_ak1_laengeres_praefix_des_nachrangigen_stores_zaehlt(): void
    {
        $this->failover(['array', 'database']);
        $kennung = $this->kennungFuer(256);

        $this->versuch($kennung);

        $this->assertSame(1, $this->app['cache']->store('array')->get($this->gehasht($kennung)));
    }

    // AK3
    public function test_ak3_passender_schluessel_bleibt_bei_failover_unveraendert(): void
    {
        $this->failover(['array', 'database']);
        $kennung = $this->kennungFuer(255);

        $this->versuch($kennung);

        $this->assertSame(1, $this->app['cache']->store('array')->get($kennung.'|'.self::IP));
    }

    // AK1: Fällt der erste Store aus, sperrt der nachrangige auch lange Kennungen.
    public function test_ak1_lange_kennung_sperrt_nach_ausfall_des_ersten_stores(): void
    {
        config()->set('cache.stores.kaputt', ['driver' => 'gibt-es-nicht']);
        $this->failover(['kaputt', 'database']);
        $kennung = $this->kennungFuer(256);

        $this->versuche(5, $kennung);

        $this->assertTrue($this->gesperrt($kennung));
    }

    // AK1: verschachtelt
    public function test_ak1_failover_im_failover(): void
    {
        config()->set('cache.stores.innen', ['driver' => 'failover', 'stores' => ['database']]);
        $this->failover(['array', 'innen']);
        $kennung = $this->kennungFuer(256);

        $this->versuch($kennung);

        $this->assertSame(1, $this->app['cache']->store('array')->get($this->gehasht($kennung)));
    }
}
