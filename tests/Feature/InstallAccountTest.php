<?php

namespace Sixtec\Monitor\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Sixtec\Monitor\PanelClient;
use Sixtec\Monitor\Tests\TestCase;

/**
 * `sixtec:monitor:install` without a key: create the account or log in
 * against the Sixtec Monitor panel, then install as usual.
 */
class InstallAccountTest extends TestCase
{
    use RefreshDatabase;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        Sleep::fake();

        $this->directory = sys_get_temp_dir().'/sixtec-monitor-account-'.uniqid();
        mkdir($this->directory.'/storage/app', 0777, true);
        file_put_contents($this->directory.'/.env', "APP_NAME=Lawify\n");
        $this->app->useEnvironmentPath($this->directory);
        $this->app->useStoragePath($this->directory.'/storage');

        config([
            'sixtec-monitor.key' => null,
            'sixtec-monitor.url' => PanelClient::LEGACY_URL,
            'sixtec-monitor.panel' => 'https://monitor.test',
            'app.url' => 'https://lawify.com.br',
        ]);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->directory));

        parent::tearDown();
    }

    private function env(): string
    {
        return (string) file_get_contents($this->directory.'/.env');
    }

    public function test_create_account_leaves_with_the_key_and_the_panel_url(): void
    {
        Http::fake([
            'monitor.test/api/v1/subdomains/acme?*' => Http::response(['available' => false, 'reason' => 'Este endereço já está em uso.']),
            'monitor.test/api/v1/subdomains/acme-software?*' => Http::response(['available' => true, 'host' => 'acme-software.monitor.test']),
            'monitor.test/api/v1/signup' => Http::response(['signup_id' => '01J', 'expires_in' => 600], 202),
            'monitor.test/api/v1/signup/01J/verify' => Http::sequence()
                ->push(['error' => 'Código incorreto. Restam 4 tentativa(s).'], 422)
                ->push([
                    'organization' => ['name' => 'Acme Software', 'slug' => 'acme-software', 'url' => 'https://acme-software.monitor.test'],
                    'application' => ['name' => 'Lawify'],
                    'environment' => ['name' => 'testing'],
                    'ingest_url' => 'https://monitor.test/api/v1/health',
                    'push_key' => 'smk_created',
                    'password_link' => 'https://monitor.test/acesso/01J?signature=x',
                ], 201),
            'monitor.test/api/v1/health' => Http::response(['state' => 'ok']),
        ]);

        $this->artisan('sixtec:monitor:install --mode=scheduler')
            ->expectsChoice('Do you have a Sixtec Monitor account?', 'Create account', ['Create account', 'Log in with my account', 'I already have a push key'])
            ->expectsQuestion('Your name', 'Ana Souza')
            ->expectsQuestion('Work e-mail', 'ana@acme.com.br')
            ->expectsQuestion('Company name', 'Acme Software')
            ->expectsQuestion('Address of your panel (subdomain)', 'acme')
            ->expectsOutputToContain('Este endereço já está em uso.')
            ->expectsQuestion('Address of your panel (subdomain)', 'acme-software')
            ->expectsOutputToContain('acme-software.monitor.test is available.')
            ->expectsConfirmation('Do you accept the Terms of Use and the Privacy Policy?', 'yes')
            ->expectsOutputToContain('We sent a 6-digit code to ana@acme.com.br. It is valid for 10 minutes.')
            ->expectsQuestion('Code from the e-mail', '000000')
            ->expectsOutputToContain('Código incorreto')
            ->expectsQuestion('Code from the e-mail', '482913')
            ->expectsOutputToContain('Account created: https://acme-software.monitor.test')
            ->expectsOutputToContain('Set your password (link valid for 24 h): https://monitor.test/acesso/01J')
            ->expectsOutputToContain('Test report accepted')
            ->assertSuccessful();

        Http::assertSent(fn (Request $request) => $request->url() === 'https://monitor.test/api/v1/subdomains/acme-software?email=ana%40acme.com.br');

        Http::assertSent(fn (Request $request) => $request->url() === 'https://monitor.test/api/v1/signup'
            && $request['email'] === 'ana@acme.com.br'
            && $request['slug'] === 'acme-software'
            && $request['application'] === 'Lawify'
            && $request['environment'] === 'testing'
            && $request['url'] === 'https://lawify.com.br'
            && $request['terms'] === true);

        Http::assertSent(fn (Request $request) => $request->url() === 'https://monitor.test/api/v1/health'
            && $request->hasHeader('Authorization', 'Bearer smk_created'));

        $this->assertStringContainsString("SIXTEC_MONITOR_URL=https://monitor.test/api/v1/health\n", $this->env());
        $this->assertStringContainsString("SIXTEC_MONITOR_KEY=smk_created\n", $this->env());
    }

    public function test_refusing_the_terms_creates_nothing(): void
    {
        Http::fake(['monitor.test/api/v1/subdomains/*' => Http::response(['available' => true, 'host' => 'acme.monitor.test'])]);

        $this->artisan('sixtec:monitor:install --mode=scheduler')
            ->expectsChoice('Do you have a Sixtec Monitor account?', 'Create account', ['Create account', 'Log in with my account', 'I already have a push key'])
            ->expectsQuestion('Your name', 'Ana')
            ->expectsQuestion('Work e-mail', 'ana@acme.com.br')
            ->expectsQuestion('Company name', 'Acme')
            ->expectsQuestion('Address of your panel (subdomain)', 'acme')
            ->expectsConfirmation('Do you accept the Terms of Use and the Privacy Policy?', 'no')
            ->assertFailed();

        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/signup'));
        $this->assertStringNotContainsString('SIXTEC_MONITOR_KEY', $this->env());
    }

    public function test_log_in_waits_for_the_browser_approval(): void
    {
        Http::fake([
            'monitor.test/api/v1/device' => Http::response([
                'device_code' => 'dev-123',
                'user_code' => 'WDJB-MJHT',
                'verification_uri' => 'https://monitor.test/ativar',
                'verification_uri_complete' => 'https://monitor.test/ativar?code=WDJB-MJHT',
                'interval' => 5,
                'expires_in' => 600,
            ], 201),
            'monitor.test/api/v1/device/token' => Http::sequence()
                ->push(['status' => 'pending'], 202)
                ->push(['status' => 'pending'], 202)
                ->push([
                    'status' => 'approved',
                    'organization' => ['name' => 'Acme', 'url' => 'https://acme.monitor.test'],
                    'application' => ['name' => 'Lawify'],
                    'environment' => ['name' => 'testing', 'created' => true],
                    'ingest_url' => 'https://monitor.test/api/v1/health',
                    'push_key' => 'smk_device',
                ]),
            'monitor.test/api/v1/health' => Http::response(['state' => 'ok']),
        ]);

        $this->artisan('sixtec:monitor:install --mode=scheduler')
            ->expectsChoice('Do you have a Sixtec Monitor account?', 'Log in with my account', ['Create account', 'Log in with my account', 'I already have a push key'])
            ->expectsOutputToContain('Open https://monitor.test/ativar and enter the code')
            ->expectsOutputToContain('Organization Acme (https://acme.monitor.test)')
            ->expectsOutputToContain('Application Lawify · environment testing (new)')
            ->assertSuccessful();

        Sleep::assertSleptTimes(3);
        $this->assertStringContainsString("SIXTEC_MONITOR_KEY=smk_device\n", $this->env());
        $this->assertStringContainsString("SIXTEC_MONITOR_URL=https://monitor.test/api/v1/health\n", $this->env());
    }

    public function test_log_in_denied_in_the_browser_installs_nothing(): void
    {
        Http::fake([
            'monitor.test/api/v1/device' => Http::response(['device_code' => 'd', 'user_code' => 'BBBB-CCCC', 'verification_uri' => 'u', 'verification_uri_complete' => 'u', 'interval' => 5, 'expires_in' => 600], 201),
            'monitor.test/api/v1/device/token' => Http::response(['status' => 'denied', 'error' => 'O acesso foi recusado no navegador.'], 403),
        ]);

        $this->artisan('sixtec:monitor:install --mode=scheduler')
            ->expectsChoice('Do you have a Sixtec Monitor account?', 'Log in with my account', ['Create account', 'Log in with my account', 'I already have a push key'])
            ->expectsOutputToContain('O acesso foi recusado no navegador.')
            ->assertFailed();

        $this->assertStringNotContainsString('SIXTEC_MONITOR_KEY', $this->env());
    }

    public function test_an_smk_key_points_the_agent_to_the_new_panel(): void
    {
        Http::fake(['monitor.test/api/v1/health' => Http::response(['state' => 'ok'])]);

        $this->artisan('sixtec:monitor:install --key=smk_from_panel --mode=scheduler')
            ->doesntExpectOutputToContain('set the agent interval')
            ->assertSuccessful();

        $this->assertStringContainsString("SIXTEC_MONITOR_URL=https://monitor.test/api/v1/health\n", $this->env());
    }

    public function test_an_sxs_key_keeps_the_legacy_panel(): void
    {
        Http::fake(['sixtec.com.br/*' => Http::response(['state' => 'ok'], 202)]);

        $this->artisan('sixtec:monitor:install --key=sxs_legacy --mode=scheduler')->assertSuccessful();

        $this->assertStringNotContainsString('SIXTEC_MONITOR_URL', $this->env());
        Http::assertSent(fn (Request $request) => $request->url() === PanelClient::LEGACY_URL);
    }

    public function test_without_a_terminal_it_asks_for_the_key_flag(): void
    {
        $this->artisan('sixtec:monitor:install', ['--mode' => 'scheduler', '--no-interaction' => true])
            ->expectsOutputToContain('In a pipeline pass --key=')
            ->assertFailed();
    }
}
