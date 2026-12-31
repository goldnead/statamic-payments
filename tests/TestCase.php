<?php

namespace Goldnead\StatamicPayments\Tests;

use Goldnead\StatamicPayments\Contracts\PaymentGateway;
use Goldnead\StatamicPayments\ServiceProvider;
use Goldnead\StatamicPayments\Tests\Support\FakeGateway;
use Illuminate\Filesystem\Filesystem;
use Statamic\Testing\AddonTestCase;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;

abstract class TestCase extends AddonTestCase
{
    use PreventsSavingStacheItemsToDisk;

    protected string $addonServiceProvider = ServiceProvider::class;

    protected FakeGateway $gateway;

    /** Where this test's roles.yaml and groups.yaml go; removed again in tearDown. */
    private ?string $usersDirectory = null;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        // SQLite in memory unless something says otherwise, which is what every
        // local run and most of CI wants.
        //
        // The exception is the one property SQLite cannot demonstrate: this
        // package guards two money paths with unique indexes rather than row
        // locks, precisely because `lockForUpdate()` compiles to nothing on
        // SQLite. A claim that is only ever exercised on the engine with the
        // weakest guarantees is a claim nobody has actually seen work. So CI
        // runs the same tests again with `DB_CONNECTION=mysql` and `=pgsql`.
        $app['config']->set('database.default', env('DB_CONNECTION', 'testing'));
        $app['config']->set('statamic.system.multisite', false);

        // Roles and groups live in YAML files. By default those are the files
        // in the Testbench skeleton under vendor/, which every run adds to and
        // nothing removes. Statamic builds one stache index per role, so the
        // suite got slower with every run. A directory of its own per test
        // keeps it at the speed of its first run.
        $this->usersDirectory = sys_get_temp_dir().'/payments-tests-'.getmypid().'-'.uniqid();
        $app['config']->set('statamic.users.repositories.file.paths.roles', $this->usersDirectory.'/roles.yaml');
        $app['config']->set('statamic.users.repositories.file.paths.groups', $this->usersDirectory.'/groups.yaml');

        $app['config']->set('statamic-payments.products', [
            'noten-paket' => ['name' => 'Notenpaket', 'amount_cent' => 1900],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        // The fake is the point, not a convenience: without it every test that
        // proves "the caller is not believed" would need the network, and a
        // test that needs the network is a test that gets skipped.
        $this->gateway = new FakeGateway;
        $this->app->instance(PaymentGateway::class, $this->gateway);
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        if ($this->usersDirectory !== null && is_dir($this->usersDirectory)) {
            (new Filesystem)->deleteDirectory($this->usersDirectory);
        }
    }
}
