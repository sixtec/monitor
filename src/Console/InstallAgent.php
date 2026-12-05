<?php

namespace Sixtec\Monitor\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Sixtec\Monitor\PanelAccount;
use Sixtec\Monitor\PanelClient;
use Sixtec\Monitor\Report;

/**
 * Installs the agent: gets a push key, writes it and the mode to .env, sends
 * a test report and turns on continuous pushing.
 *
 * Without --key, in a terminal, it offers three paths:
 * - Create account: e-mail + 6-digit code; leaves with the organization,
 *   the application, the environment and the key ready on the panel.
 * - Log in with my account: shows a code to approve in the browser.
 * - I already have a push key: asks for it.
 *
 * - With systemd (VPS), generates the `sixtec-monitor-<app>` service. Running
 *   as root, installs and starts it; otherwise writes the unit to storage/
 *   and prints the three sudo commands.
 * - Without systemd (shared hosting), uses the app's scheduler, which cron
 *   already runs: nothing to install on the system.
 */
class InstallAgent extends Command
{
    protected $signature = 'sixtec:monitor:install
                            {--key= : Push key generated in the panel}
                            {--mode= : service or scheduler (default: detects systemd)}
                            {--cron-minutes=1 : In scheduler mode, how often cron runs}
                            {--skip-test : Do not send the test report}';

    protected $description = 'Install the Sixtec Monitor agent (systemd service or scheduler)';

    private const CREATE = 'Create account';

    private const LOGIN = 'Log in with my account';

    private const KEY = 'I already have a push key';

    public function handle(Report $report, PanelClient $panel, PanelAccount $account): int
    {
        $key = (string) ($this->option('key') ?: config('sixtec-monitor.key'));
        $url = null;

        if ($key === '') {
            if (! $this->input->isInteractive()) {
                $this->error('No push key. In a pipeline pass --key=…: an account is only created in an interactive terminal.');

                return self::FAILURE;
            }

            $connected = match ($this->choice('Do you have a Sixtec Monitor account?', [self::CREATE, self::LOGIN, self::KEY], 0)) {
                self::CREATE => $this->createAccount($account),
                self::LOGIN => $this->logIn($account),
                default => ['key' => (string) $this->secret('Push key (panel › the environment › "Chave de envio")'), 'url' => null],
            };

            if ($connected === null) {
                return self::FAILURE;
            }

            ['key' => $key, 'url' => $url] = $connected;
        }

        if (! str_starts_with($key, 'smk_') && ! str_starts_with($key, 'sxs_')) {
            $this->error('A push key starts with smk_ (or sxs_ on the legacy panel). Generate one in the panel.');

            return self::FAILURE;
        }

        // smk_ keys belong to the Sixtec Monitor panel: send there, unless
        // SIXTEC_MONITOR_URL already points somewhere else.
        if ($url === null && str_starts_with($key, 'smk_') && config('sixtec-monitor.url') === PanelClient::LEGACY_URL) {
            $url = $account->ingestUrl();
        }

        if ($url !== null) {
            config(['sixtec-monitor.url' => $url]);
        }

        $mode = (string) ($this->option('mode') ?: ($this->hasSystemd() ? 'service' : 'scheduler'));

        if (! in_array($mode, ['service', 'scheduler'], true)) {
            $this->error('Invalid mode: use service or scheduler.');

            return self::FAILURE;
        }

        $cronMinutes = max(1, (int) $this->option('cron-minutes'));

        config(['sixtec-monitor.key' => $key, 'sixtec-monitor.mode' => $mode]);

        if (! $this->option('skip-test') && ! $this->test($report, $panel)) {
            return self::FAILURE;
        }

        $this->writeEnv([
            ...($url !== null ? ['SIXTEC_MONITOR_URL' => $url] : []),
            'SIXTEC_MONITOR_KEY' => $key,
            'SIXTEC_MONITOR_MODE' => $mode,
            ...($mode === 'scheduler' && $cronMinutes > 1 ? ['SIXTEC_MONITOR_SCHEDULER_MINUTES' => (string) $cronMinutes] : []),
        ]);

        // The legacy panel (sxs_ keys) has an interval setting per monitor; the
        // Sixtec Monitor panel reads it from the reports.
        $legacy = str_starts_with($key, 'sxs_');

        $mode === 'service' ? $this->installService($legacy) : $this->explainScheduler($cronMinutes, $legacy);

        if (app()->configurationIsCached()) {
            $this->warn('Config is cached: run php artisan config:cache so the app reads the new key.');
        }

        // On a developer's machine, not on the server: the skill is committed to the repository.
        if (app()->isLocal()) {
            $this->line('Using Claude Code, Codex or Antigravity? php artisan sixtec:monitor:skills teaches them how to use the monitor.');
        }

        return self::SUCCESS;
    }

    /**
     * "Create account": everything in the terminal, confirmed by a code sent
     * by e-mail. Nothing is created on the panel before the code.
     *
     * @return array{key: string, url: string}|null
     */
    private function createAccount(PanelAccount $account): ?array
    {
        $this->line("Creating your account at {$account->base()}");

        $name = $this->askRequired('Your name');
        $email = $this->askRequired('Work e-mail');
        $company = $this->askRequired('Company name');
        $slug = $this->askSubdomain($account, Str::limit(Str::slug($company), 30, ''), $email);

        if ($slug === null) {
            return null;
        }

        $this->line("Terms of Use: {$account->termsUrl()}");
        $this->line("Privacy Policy: {$account->privacyUrl()}");

        if (! $this->confirm('Do you accept the Terms of Use and the Privacy Policy?')) {
            $this->error('The account is only created after accepting the terms.');

            return null;
        }

        $started = $account->startSignup([
            'name' => $name,
            'email' => $email,
            'organization' => $company,
            'slug' => $slug,
            'terms' => true,
            ...$this->appDetails(),
        ]);

        if ($started['status'] !== 202) {
            $this->error($this->panelError($started));

            return null;
        }

        $minutes = (int) ceil(((int) ($started['body']['expires_in'] ?? 600)) / 60);
        $this->info("We sent a 6-digit code to {$email}. It is valid for {$minutes} minutes.");

        while (true) {
            $verified = $account->verifySignup((string) $started['body']['signup_id'], $this->askRequired('Code from the e-mail'));

            if ($verified['status'] === 201) {
                break;
            }

            if ($verified['status'] !== 422) {
                $this->error($this->panelError($verified));

                return null;
            }

            $this->warn($this->panelError($verified));
        }

        $body = $verified['body'];

        $this->info("✓ Account created: {$body['organization']['url']}");
        $this->info("✓ Application {$body['application']['name']} · environment {$body['environment']['name']}");
        $this->line("→ Set your password (link valid for 24 h): {$body['password_link']}");

        return ['key' => (string) $body['push_key'], 'url' => (string) $body['ingest_url']];
    }

    /**
     * "Log in with my account": a device code approved in the browser by an
     * owner or admin of the organization.
     *
     * @return array{key: string, url: string}|null
     */
    private function logIn(PanelAccount $account): ?array
    {
        $device = $account->startDevice($this->appDetails());

        if ($device['status'] !== 201) {
            $this->error($this->panelError($device));

            return null;
        }

        $body = $device['body'];
        $interval = max(1, (int) ($body['interval'] ?? 5));

        $this->line("Open {$body['verification_uri']} and enter the code: <options=bold>{$body['user_code']}</>");
        $this->line("Or go straight to: {$body['verification_uri_complete']}");
        $this->line('Waiting for approval…');

        for ($tries = (int) ceil(((int) ($body['expires_in'] ?? 600)) / $interval); $tries > 0; $tries--) {
            Sleep::for($interval)->seconds();

            $poll = $account->pollDevice((string) $body['device_code']);

            if ($poll['status'] === 202) {
                continue;
            }

            if ($poll['status'] !== 200) {
                $this->error($this->panelError($poll));

                return null;
            }

            $approved = $poll['body'];
            $created = ($approved['environment']['created'] ?? false) ? 'new' : 'existing, new key';

            $this->info("✓ Organization {$approved['organization']['name']} ({$approved['organization']['url']})");
            $this->info("✓ Application {$approved['application']['name']} · environment {$approved['environment']['name']} ({$created})");

            return ['key' => (string) $approved['push_key'], 'url' => (string) $approved['ingest_url']];
        }

        $this->error('The code expired before being approved. Run the install again.');

        return null;
    }

    private function askSubdomain(PanelAccount $account, string $suggestion, string $email): ?string
    {
        for ($tries = 5; $tries > 0; $tries--) {
            $slug = Str::lower(trim((string) $this->ask('Address of your panel (e.g. acme)', $suggestion !== '' ? $suggestion : null)));
            $check = $account->subdomain($slug, $email);

            if ($check['status'] === 0) {
                $this->error($this->panelError($check));

                return null;
            }

            if (($check['body']['available'] ?? false) === true) {
                $this->info("{$check['body']['host']} is available.");

                return $slug;
            }

            $this->warn((string) ($check['body']['reason'] ?? 'This address is not available.'));
            $suggestion = '';
        }

        $this->error('No available address chosen.');

        return null;
    }

    private function askRequired(string $question): string
    {
        do {
            $answer = trim((string) $this->ask($question));
        } while ($answer === '');

        return $answer;
    }

    /**
     * What the panel can learn from the app itself, so nobody has to type it.
     *
     * @return array{application: string, environment: string, url: string|null}
     */
    private function appDetails(): array
    {
        return [
            'application' => (string) config('app.name'),
            'environment' => (string) app()->environment(),
            'url' => is_string(config('app.url')) ? config('app.url') : null,
        ];
    }

    /**
     * @param  array{status: int, body: array<string, mixed>}  $response
     */
    private function panelError(array $response): string
    {
        return (string) ($response['body']['error'] ?? "The panel answered HTTP {$response['status']}.");
    }

    private function test(Report $report, PanelClient $panel): bool
    {
        $this->info('Building the report and sending it to the panel…');

        $data = $report->build();
        $this->table(['Component', 'Status', 'Message'], array_map(
            fn (array $check): array => [$check['label'], $check['status'], (string) $check['message']],
            $data['checks'],
        ));

        $result = $panel->send($data);

        if (! $result['sent']) {
            $this->error((string) $result['error']);

            return false;
        }

        $this->info('Test report accepted. Panel state: '.($result['state'] ?? $data['status']).'.');

        return true;
    }

    private function installService(bool $legacy): void
    {
        $name = 'sixtec-monitor-'.(Str::slug((string) config('app.name')) ?: 'app');
        $unit = $this->renderUnit($name);

        if ($this->isRoot()) {
            file_put_contents("/etc/systemd/system/{$name}.service", $unit);
            Process::run(['systemctl', 'daemon-reload']);
            $started = Process::run(['systemctl', 'enable', '--now', "{$name}.service"]);

            $started->successful()
                ? $this->info("Service {$name} installed and running. Follow it with: journalctl -u {$name} -f")
                : $this->error("systemd did not start the service: {$started->errorOutput()}");
        } else {
            $file = storage_path("app/sixtec-monitor/{$name}.service");
            @mkdir(dirname($file), 0755, true);
            file_put_contents($file, $unit);

            $this->info("Service written to {$file}. To install it, run as root:");
            $this->line("  sudo cp {$file} /etc/systemd/system/{$name}.service");
            $this->line('  sudo systemctl daemon-reload');
            $this->line("  sudo systemctl enable --now {$name}.service");
            $this->line("Then: journalctl -u {$name} -f");
        }

        if ($legacy) {
            $this->line('In the panel, set the agent interval to 1 minute.');
        }
    }

    private function explainScheduler(int $cronMinutes, bool $legacy): void
    {
        $this->info("Scheduler mode: the app's schedule:run sends the report — nothing to install on the system.");
        $this->line("Make sure the app's cron entry exists:");
        $this->line('  * * * * * cd '.base_path().' && php artisan schedule:run >> /dev/null 2>&1');
        if ($legacy) {
            $this->line("In the panel, set the agent interval to {$cronMinutes} minute(s) — the cron interval.");
        }
    }

    private function renderUnit(string $name): string
    {
        $owner = function_exists('posix_getpwuid') ? posix_getpwuid((int) fileowner(base_path())) : false;
        $group = function_exists('posix_getgrgid') ? posix_getgrgid((int) filegroup(base_path())) : false;

        return strtr((string) file_get_contents(__DIR__.'/../../stubs/sixtec-monitor.service.stub'), [
            '{{app_name}}' => (string) config('app.name'),
            '{{name}}' => $name,
            '{{user}}' => $owner['name'] ?? get_current_user(),
            '{{group}}' => $group['name'] ?? ($owner['name'] ?? get_current_user()),
            '{{path}}' => base_path(),
            '{{php}}' => PHP_BINARY,
        ]);
    }

    /**
     * @param  array<string, string>  $values
     */
    private function writeEnv(array $values): void
    {
        $file = app()->environmentFilePath();
        $contents = is_readable($file) ? (string) file_get_contents($file) : '';

        foreach ($values as $variable => $value) {
            $line = $variable.'='.$value;
            $pattern = '/^'.preg_quote($variable, '/').'=.*$/m';

            $contents = preg_match($pattern, $contents)
                ? (string) preg_replace_callback($pattern, fn (): string => $line, $contents)
                : ltrim(rtrim($contents, "\n")."\n{$line}\n", "\n");
        }

        file_put_contents($file, $contents);
    }

    protected function hasSystemd(): bool
    {
        return is_dir('/run/systemd/system');
    }

    protected function isRoot(): bool
    {
        return function_exists('posix_geteuid') && posix_geteuid() === 0;
    }
}
