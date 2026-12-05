<?php

namespace Sixtec\Monitor;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Talks to the Sixtec Monitor panel's account API, used by
 * `sixtec:monitor:install` to create an account ("Create account") or to
 * connect this app to an existing one ("Log in with my account", a device
 * code approved in the browser).
 *
 * Every call returns the HTTP status and the JSON body; status 0 means the
 * panel could not be reached. Nothing here is logged: the responses carry the
 * push key.
 */
class PanelAccount
{
    public function base(): string
    {
        return rtrim((string) config('sixtec-monitor.panel'), '/');
    }

    public function ingestUrl(): string
    {
        return $this->base().'/api/v1/health';
    }

    public function termsUrl(): string
    {
        return $this->base().'/termos';
    }

    public function privacyUrl(): string
    {
        return $this->base().'/privacidade';
    }

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    public function subdomain(string $slug, ?string $email = null): array
    {
        // With the e-mail, a slug reserved by this person's own pending signup counts as free.
        return $this->request('get', '/subdomains/'.rawurlencode($slug), array_filter(['email' => $email]));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{status: int, body: array<string, mixed>}
     */
    public function startSignup(array $data): array
    {
        return $this->request('post', '/signup', $data);
    }

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    public function verifySignup(string $signupId, string $code): array
    {
        return $this->request('post', '/signup/'.rawurlencode($signupId).'/verify', ['code' => $code]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{status: int, body: array<string, mixed>}
     */
    public function startDevice(array $data): array
    {
        return $this->request('post', '/device', $data);
    }

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    public function pollDevice(string $deviceCode): array
    {
        return $this->request('post', '/device/token', ['device_code' => $deviceCode]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{status: int, body: array<string, mixed>}
     */
    private function request(string $method, string $path, array $data = []): array
    {
        try {
            $response = Http::acceptJson()
                ->withUserAgent('sixtec-monitor/'.Report::agentVersion())
                ->connectTimeout(5)
                ->timeout(15)
                ->{$method}($this->base().'/api/v1'.$path, $data);
        } catch (Throwable) {
            return ['status' => 0, 'body' => ['error' => 'Could not reach the panel at '.$this->base().'.']];
        }

        $body = $response->json();

        return [
            'status' => $response->status(),
            'body' => is_array($body) ? $body : ['error' => "The panel answered HTTP {$response->status()}."],
        ];
    }
}
