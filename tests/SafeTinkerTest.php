<?php

namespace MohamedLamineTbal\TinkerSafe\Tests;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Laravel\Tinker\TinkerServiceProvider;
use MohamedLamineTbal\TinkerSafe\SafeTinkerCommand;
use MohamedLamineTbal\TinkerSafe\TinkerSafeServiceProvider;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use Psy\Configuration;

class SafeTinkerTest extends TestCase
{
    private string $secondDatabase;

    protected function getPackageProviders($app): array
    {
        return [TinkerServiceProvider::class, TinkerSafeServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $this->secondDatabase = tempnam(sys_get_temp_dir(), 'tinker-safe');

        $app['config']->set('database.connections.second', ['driver' => 'sqlite', 'database' => $this->secondDatabase]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([null, 'second'] as $connection) {
            Schema::connection($connection)->dropIfExists('users');
            Schema::connection($connection)->create('users', fn ($table) => $table->unsignedBigInteger('id')->primary());
            DB::connection($connection)->table('users')->insert([['id' => 1], ['id' => 2], ['id' => 3]]);
        }

        // Tinker then has to open this connection itself.
        DB::purge('second');
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('users');

        // Windows can't delete a file that is still open.
        DB::purge('second');
        unlink($this->secondDatabase);

        parent::tearDown();
    }

    public function test_changes_are_undone_on_every_connection(): void
    {
        $output = $this->tinkerSafe("DB::table('users')->delete(); DB::connection('second')->table('users')->delete();".
            "echo 'left: '.DB::table('users')->count().DB::connection('second')->table('users')->count();");

        $this->assertStringContainsString('Safe mode is on', $output);
        $this->assertStringContainsString('left: 00', $output);
        $this->assertStringContainsString('Your database changes were undone', $output);
        $this->assertUsers(3);
        $this->assertUsers(3, 'second');
    }

    public function test_changes_are_undone_each_time_the_command_runs(): void
    {
        $this->tinkerSafe("DB::table('users')->delete();");
        $this->tinkerSafe("DB::table('users')->delete();");

        $this->assertUsers(3);
    }

    public function test_changes_are_undone_after_an_error(): void
    {
        $output = $this->tinkerSafe("DB::table('users')->delete(); throw new Exception('Oops');");

        $this->assertStringContainsString('Oops', $output);
        $this->assertStringContainsString('Your database changes were undone', $output);
        $this->assertUsers(3);
    }

    public function test_changes_are_undone_when_dd_ends_the_session(): void
    {
        $output = $this->runInOwnProcess(['--execute=DB::table("users")->delete(); dd("bye");']);

        $this->assertStringContainsString('bye', $output);
        $this->assertStringContainsString('Your database changes were undone', $output);
        $this->assertUsers(3, 'second');
    }

    public function test_changes_from_piped_code_are_undone(): void
    {
        $output = $this->runInOwnProcess([], "DB::table('users')->delete();\necho 'left: '.DB::table('users')->count();\n");

        $this->assertStringContainsString('left: 0', $output);
        $this->assertStringContainsString('Your database changes were undone', $output);
        $this->assertUsers(3, 'second');
    }

    public function test_a_commit_is_blocked(): void
    {
        $output = $this->tinkerSafe("DB::table('users')->delete(); DB::commit();");

        $this->assertStringContainsString('Safe mode blocked this commit', $output);
        $this->assertUsers(3);
    }

    public function test_code_that_uses_a_transaction_works_and_is_undone(): void
    {
        $output = $this->tinkerSafe("DB::transaction(fn () => DB::table('users')->delete());".
            "DB::beginTransaction(); DB::table('users')->insert(['id' => 4]); DB::commit();".
            "echo 'left: '.DB::table('users')->count();");

        $this->assertStringContainsString('left: 1', $output);
        $this->assertUsers(3);
    }

    public function test_changes_after_a_manual_rollback_are_undone(): void
    {
        $this->tinkerSafe("DB::rollBack(); DB::table('users')->delete();");

        $this->assertUsers(3);
    }

    public function test_changes_after_a_reconnect_are_undone(): void
    {
        $this->tinkerSafe("DB::reconnect('second'); DB::connection('second')->table('users')->delete();");

        $this->assertUsers(3, 'second');
    }

    public function test_it_warns_when_changes_were_saved_by_a_raw_commit(): void
    {
        $output = $this->tinkerSafe("DB::connection('second')->table('users')->delete(); DB::connection('second')->statement('COMMIT');");

        $this->assertStringContainsString('Some changes on [second] may be saved for good', $output);
        $this->assertStringNotContainsString('Your database changes were undone', $output);
        $this->assertUsers(0, 'second');
    }

    public function test_truncate_never_empties_a_table_for_good(): void
    {
        $output = $this->tinkerSafe("DB::table('users')->where('id', 1)->delete(); DB::table('users')->truncate();");

        $this->assertStringContainsString('Your database changes were undone', $output);
        $this->assertUsers(3);
    }

    #[TestWith(["DB::table('users')->truncate();"])]
    #[TestWith(["Schema::table('users', fn (\$table) => \$table->string('name')->nullable());"])]
    #[TestWith(["Schema::create('posts', fn (\$table) => \$table->id());"])]
    #[TestWith(["Schema::drop('users');"])]
    #[TestWith(["Schema::rename('users', 'people');"])]
    public function test_mysql_commands_that_are_saved_at_once_are_blocked(string $code): void
    {
        $this->skipUnlessMySql();

        $output = $this->tinkerSafe("DB::table('users')->where('id', 1)->delete(); $code");

        $this->assertStringContainsString('Safe mode blocked this command', $output);
        $this->assertStringContainsString('Your database changes were undone', $output);
        $this->assertUsers(3);
    }

    public function test_temporary_tables_still_work_on_mysql(): void
    {
        $this->skipUnlessMySql();

        $output = $this->tinkerSafe("DB::statement('create temporary table t (id int)'); DB::table('t')->insert(['id' => 1]);".
            "echo 'rows: '.DB::table('t')->count(); DB::statement('drop temporary table t');");

        $this->assertStringContainsString('rows: 1', $output);
        $this->assertStringContainsString('Your database changes were undone', $output);
    }

    public function test_changes_after_a_raw_commit_on_mysql_are_undone(): void
    {
        $this->skipUnlessMySql();

        $output = $this->tinkerSafe("DB::table('users')->where('id', 1)->delete(); DB::statement('COMMIT');".
            "DB::table('users')->where('id', 2)->delete();");

        $this->assertStringContainsString('may be saved for good', $output);
        $this->assertUsers(2);
    }

    public function test_others_can_change_the_records_that_were_only_searched_on_mysql(): void
    {
        $this->skipUnlessMySql();

        // The "+ 0" makes MySQL search the whole table instead of using the index.
        $output = $this->tinkerSafe("DB::table('users')->whereRaw('id + 0 = 1')->delete();".
            "config(['database.connections.visitor' => DB::connection()->getConfig()]);".
            "DB::connection('visitor')->statement('SET innodb_lock_wait_timeout = 1');".
            "echo 'changed by visitor: '.DB::connection('visitor')->table('users')->where('id', 2)->delete();");

        $this->assertStringContainsString('changed by visitor: 1', $output);
        $this->assertUsers(3);
    }

    public function test_normal_tinker_still_saves_changes(): void
    {
        $this->tinkerSafe("DB::table('users')->where('id', 1)->delete();");

        Artisan::call('tinker', ['--execute' => "DB::table('users')->where('id', 2)->delete(); DB::beginTransaction(); DB::commit();"]);

        $this->assertStringNotContainsString('Safe mode', Artisan::output());

        // SQL Server returns the ids as text.
        $ids = DB::table('users')->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id);
        $this->assertSame([1, 3], $ids->all());
    }

    public function test_the_users_own_psysh_settings_are_kept_without_process_copies(): void
    {
        file_put_contents($usersFile = tempnam(sys_get_temp_dir(), 'psysh'), "<?php return ['startupMessage' => 'Hello', 'usePcntl' => true];");
        SafeTinkerCommand::$psyshConfig = $usersFile;

        $config = new Configuration(['configFile' => __DIR__.'/../src/psysh.php']);

        SafeTinkerCommand::$psyshConfig = null;
        unlink($usersFile);

        $this->assertSame('Hello', $config->getStartupMessage());
        $this->assertFalse($config->usePcntl());
    }

    private function skipUnlessMySql(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'])) {
            $this->markTestSkipped('Only MySQL and MariaDB save some commands at once.');
        }
    }

    private function tinkerSafe(string $code): string
    {
        Artisan::call('tinker:safe', ['--execute' => $code]);

        // Long messages are wrapped over several lines.
        return preg_replace('/\s+/', ' ', Artisan::output());
    }

    /**
     * Uses the second database, because another process can't see an in-memory one.
     */
    private function runInOwnProcess(array $arguments, string $input = ''): string
    {
        return Process::env(['DB_URL' => false, 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $this->secondDatabase])
            ->input($input)
            ->run([PHP_BINARY, 'vendor/bin/testbench', 'tinker:safe', ...$arguments])
            ->output();
    }

    private function assertUsers(int $count, ?string $connection = null): void
    {
        $this->assertSame(0, DB::connection($connection)->transactionLevel());

        // A new connection only sees what was really saved. An in-memory database has just the one.
        if (DB::connection($connection)->getDatabaseName() !== ':memory:') {
            DB::purge($connection);
        }

        $this->assertSame($count, DB::connection($connection)->table('users')->count());
    }
}
