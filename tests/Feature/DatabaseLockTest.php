<?php

namespace Tests\Feature;

use App\Support\SqliteConnection;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use PDO;
use PDOException;
use Tests\TestCase;

/** Deux écritures au même instant (page ouverte pendant la mise à jour des banques) : pas de « database is locked ». */
class DatabaseLockTest extends TestCase
{
    private string $file;

    private PDO $other;

    protected function setUp(): void
    {
        parent::setUp();

        $this->file = tempnam(sys_get_temp_dir(), 'argent-verrou-');
        config(['database.connections.essai' => ['database' => $this->file, 'busy_timeout' => 50] + config('database.connections.sqlite')]);
        $this->base()->statement('create table migrations (id integer)');
        $this->base()->statement('create table compteur (valeur integer)');
        $this->base()->insert('insert into compteur values (0)');

        $this->other = new PDO('sqlite:'.$this->file, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 0]);
    }

    protected function tearDown(): void
    {
        unset($this->other);
        DB::purge('essai');
        array_map(fn (string $end) => @unlink($this->file.$end), ['', '-wal', '-shm']);

        parent::tearDown();
    }

    private function base(): Connection
    {
        return DB::connection('essai');
    }

    public function test_a_transaction_reserves_writing_from_the_start(): void
    {
        $this->assertInstanceOf(SqliteConnection::class, $this->base());

        $this->base()->transaction(function () {
            $value = $this->base()->scalar('select valeur from compteur');

            // Personne ne peut écrire entre la lecture et l'écriture, mais tout le monde peut lire.
            try {
                $this->other->exec('update compteur set valeur = 100');
                $this->fail('L\'autre écriture aurait dû attendre.');
            } catch (PDOException $e) {
                $this->assertStringContainsString('locked', $e->getMessage());
            }
            $this->assertSame(0, (int) $this->other->query('select valeur from compteur')->fetchColumn());

            $this->base()->update('update compteur set valeur = ?', [$value + 1]);
        });

        $this->other->exec('update compteur set valeur = valeur + 1');
        $this->assertSame(2, (int) $this->base()->scalar('select valeur from compteur'));
    }

    public function test_the_connection_still_works_after_waiting_too_long(): void
    {
        $this->other->exec('begin immediate');

        try {
            $this->base()->transaction(fn () => $this->fail('La place était prise.'));
        } catch (PDOException $e) {
            $this->assertStringContainsString('locked', $e->getMessage());
        }
        $this->assertSame(0, $this->base()->transactionLevel());

        $this->other->exec('commit');
        $this->base()->transaction(fn () => $this->base()->transaction(fn () => $this->base()->update('update compteur set valeur = 5')));
        $this->assertSame(5, (int) $this->other->query('select valeur from compteur')->fetchColumn());
    }

    public function test_it_works_before_the_first_installation(): void
    {
        $this->base()->statement('drop table migrations');
        $this->base()->transaction(fn () => $this->base()->update('update compteur set valeur = 7'));

        $this->assertSame(7, (int) $this->base()->scalar('select valeur from compteur'));
    }
}
