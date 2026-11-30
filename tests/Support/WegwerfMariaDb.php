<?php

declare(strict_types=1);

namespace ITHilbert\UserAuth\Tests\Support;

use Illuminate\Filesystem\Filesystem;
use PDO;
use PDOException;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Startet für einen Testlauf eine eigene MariaDB mit leerem Datenverzeichnis (#2609, AK2).
 * Nur TCP auf 127.0.0.1 mit zufälligem Passwort; der Zugang darf nur in die Datenbank `userauth_test`.
 */
final class WegwerfMariaDb
{
    private const DATENBANK = 'userauth_test';

    private function __construct(
        private readonly Process $server,
        private readonly string $ordner,
        public readonly string $url,
    ) {}

    public static function verfuegbar(): bool
    {
        return self::programm('mariadbd') !== null && self::programm('mariadb-install-db') !== null;
    }

    /**
     * @throws RuntimeException wenn der Server nicht startet
     */
    public static function starten(): self
    {
        $ordner = sys_get_temp_dir().'/userauth-mariadb-'.bin2hex(random_bytes(8));
        mkdir($ordner, 0700);

        try {
            return self::startenIn($ordner);
        } catch (\Throwable $e) {
            (new Filesystem)->deleteDirectory($ordner);

            throw $e;
        }
    }

    public function stoppen(): void
    {
        $this->server->stop(10);
        (new Filesystem)->deleteDirectory($this->ordner);
    }

    private static function startenIn(string $ordner): self
    {
        (new Process([
            (string) self::programm('mariadb-install-db'), '--no-defaults', "--datadir=$ordner/data",
            '--auth-root-authentication-method=normal', '--skip-test-db',
        ]))->setTimeout(60)->mustRun();

        $passwort = bin2hex(random_bytes(16));
        touch("$ordner/init.sql");
        chmod("$ordner/init.sql", 0600);
        file_put_contents("$ordner/init.sql", implode("\n", [
            'CREATE DATABASE '.self::DATENBANK.' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;',
            "CREATE USER 'drossel'@'127.0.0.1' IDENTIFIED BY '$passwort';",
            'GRANT ALL ON '.self::DATENBANK.".* TO 'drossel'@'127.0.0.1';",
            "DROP USER IF EXISTS 'root'@'localhost', 'root'@'127.0.0.1', 'root'@'::1';",
        ])."\n");

        $port = self::freierPort();
        $server = new Process([
            (string) self::programm('mariadbd'), '--no-defaults', "--datadir=$ordner/data", '--bind-address=127.0.0.1',
            "--port=$port", '--socket=', '--skip-name-resolve', "--pid-file=$ordner/pid", "--init-file=$ordner/init.sql",
            "--log-error=$ordner/log",
        ]);
        $server->setTimeout(null);
        $server->disableOutput();
        $server->start();

        $bis = microtime(true) + 30;
        while (! self::erreichbar($port, $passwort)) {
            if (! $server->isRunning() || microtime(true) > $bis) {
                $server->stop(5);
                $log = is_file("$ordner/log") ? (string) file_get_contents("$ordner/log") : '';

                throw new RuntimeException('Wegwerf-MariaDB startet nicht: '.substr($log, -1500));
            }
            usleep(100_000);
        }

        return new self($server, $ordner, "mariadb://drossel:$passwort@127.0.0.1:$port/".self::DATENBANK);
    }

    private static function erreichbar(int $port, string $passwort): bool
    {
        try {
            new PDO("mysql:host=127.0.0.1;port=$port;dbname=".self::DATENBANK, 'drossel', $passwort);

            return true;
        } catch (PDOException) {
            return false; // Server nimmt noch keine Verbindung an, der Aufrufer wartet bis zur Frist.
        }
    }

    /**
     * @throws RuntimeException wenn kein Port zu bekommen ist
     */
    private static function freierPort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        if ($socket === false) {
            throw new RuntimeException('Kein freier TCP-Port auf 127.0.0.1.');
        }
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    private static function programm(string $name): ?string
    {
        return (new ExecutableFinder)->find($name, null, ['/usr/sbin', '/usr/local/sbin', '/usr/libexec']);
    }
}
