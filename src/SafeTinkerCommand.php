<?php

namespace MohamedLamineTbal\TinkerSafe;

use Illuminate\Database\Connection;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Tinker\Console\TinkerCommand;
use PDO;
use RuntimeException;

class SafeTinkerCommand extends TinkerCommand
{
    private const SAVEPOINT = 'tinker_safe';

    /**
     * The user's own PSYSH_CONFIG, loaded by psysh.php.
     */
    public static ?string $psyshConfig = null;

    protected $name = 'tinker:safe';

    protected $description = 'Interact with your application, then undo all database changes';

    private bool $isOn = false;

    private bool $isListening = false;

    public function handle()
    {
        $this->isOn = true;

        // dd() and fatal errors end PHP without reaching the "finally" below.
        register_shutdown_function($this->undoChanges(...));

        self::$psyshConfig = $_SERVER['PSYSH_CONFIG'] ?? null;
        $_SERVER['PSYSH_CONFIG'] = __DIR__.'/psysh.php';

        try {
            foreach (DB::getConnections() as $connection) {
                $this->beginTransaction($connection);
            }

            $this->listenForConnections();

            $this->components->info('Safe mode is on. Your database changes will be undone when you exit.');

            return parent::handle();
        } finally {
            $_SERVER['PSYSH_CONFIG'] = self::$psyshConfig;

            $this->undoChanges();
        }
    }

    private function listenForConnections(): void
    {
        if ($this->isListening) {
            return;
        }

        $this->isListening = true;

        Event::listen(function (ConnectionEstablished $event) {
            if ($this->isOn) {
                $this->beginTransaction($event->connection);
            }
        });

        // Laravel only sends this event before a real commit, not at the end of a nested DB::transaction().
        Event::listen(function (TransactionCommitting $event) {
            if ($this->isOn) {
                throw new RuntimeException('Safe mode blocked this commit, because it would save your changes for good.');
            }
        });

        Event::listen(function (TransactionRolledBack $event) {
            if ($this->isOn && $event->connection->transactionLevel() === 0) {
                $this->beginTransaction($event->connection);
            }
        });
    }

    private function beginTransaction(Connection $connection): void
    {
        if ($connection instanceof MySqlConnection) {
            $connection->beforeExecuting($this->blockCommandsSavedAtOnce(...));

            // If something still ends the transaction early, the next query then starts a new one.
            $connection->getPdo()->exec('SET autocommit = 0');

            // MySQL then only keeps the records you change locked, not every record it searched. It lasts for one transaction.
            $connection->getPdo()->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }

        $connection->beginTransaction();

        // The savepoint disappears if anything ends the transaction early, which undoChanges() can then detect.
        $connection->getPdo()->exec($connection->getQueryGrammar()->compileSavepoint(self::SAVEPOINT));
    }

    /**
     * MySQL saves these commands at once, together with every change made before them.
     */
    private function blockCommandsSavedAtOnce(string $query): void
    {
        if ($this->isOn && preg_match('/^\s*(alter|create|drop|rename|truncate)\b(?!\s+temporary\b)/i', $query)) {
            throw new RuntimeException('Safe mode blocked this command, because MySQL and MariaDB save it at once and it cannot be undone.');
        }
    }

    private function undoChanges(): void
    {
        if (! $this->isOn) {
            return;
        }

        $this->isOn = false;

        $connections = collect(DB::getConnections())->filter(fn ($connection) => $connection->getRawPdo() instanceof PDO);
        $notUndone = $connections->reject($this->rollBack(...))->keys();

        if ($notUndone->isEmpty()) {
            $this->components->info('Safe mode is off. Your database changes were undone.');

            return;
        }

        $this->components->error(
            "Some changes on [{$notUndone->join(', ')}] may be saved for good. ".
            'Something ended the transaction early, such as a raw COMMIT.'
        );
    }

    /**
     * Returns false when something ended the transaction before this point.
     */
    private function rollBack(Connection $connection): bool
    {
        $pdo = $connection->getPdo();
        $wasOpen = rescue(function () use ($connection, $pdo) {
            $pdo->exec($connection->getQueryGrammar()->compileSavepointRollBack(self::SAVEPOINT));

            return true;
        }, false, report: false);

        // This fails if the connection was lost or the transaction already ended. Disconnecting then undoes the rest.
        rescue(function () use ($connection, $pdo) {
            $connection->rollBack(0);

            if ($connection instanceof MySqlConnection) {
                $pdo->exec('SET autocommit = 1');
            }
        }, fn () => $connection->disconnect(), report: false);

        return $wasOpen;
    }
}
