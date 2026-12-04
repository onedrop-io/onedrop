<?php

namespace App\Sandbox\Agents;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

/**
 * Calling an AI server at a URL the user typed (their Ollama server, AI-006, or a custom server, AI-008). The platform
 * refuses private and internal addresses (unless sandbox.ollama_private_servers allows them, as on a local install),
 * pins the request to the address it checked, and doesn't follow redirects, so the URL can't be used to reach
 * the platform's own network.
 */
trait CallsUserServer
{
    /**
     * What the user calls this server in error messages ("Ollama server", "server").
     */
    abstract protected function serverName(): string;

    /**
     * The URL as a sandbox reaches it: in Docker sandboxes, "localhost" is the user's machine, reached as host.docker.internal.
     */
    protected function sandboxUrl(string $url): string
    {
        if (config('sandbox.provider') !== 'docker') {
            return $url;
        }

        return (string) preg_replace('#^(https?://)(localhost|127\.0\.0\.1|\[::1\])(?=[:/]|$)#i', '$1host.docker.internal', $url);
    }

    /**
     * A request to the server, pinned to an address that passed the guard, without following redirects.
     *
     * @throws ValidationException
     */
    protected function request(string $url, ?string $key, int $timeout = 10): PendingRequest
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        $port = parse_url($url, PHP_URL_PORT) ?? (parse_url($url, PHP_URL_SCHEME) === 'https' ? 443 : 80);
        $address = $this->allowedAddress($host);

        $request = Http::timeout($timeout)->acceptJson()->withoutRedirecting()
            ->withOptions(['curl' => [CURLOPT_RESOLVE => ["{$host}:{$port}:{$address}"]]]);

        return $key ? $request->withToken($key) : $request;
    }

    /**
     * The address to connect to for this host, refusing private, loopback and reserved ones.
     *
     * @throws ValidationException
     */
    protected function allowedAddress(string $host): string
    {
        $bare = trim($host, '[]');
        $addresses = filter_var($bare, FILTER_VALIDATE_IP) ? [$bare] : $this->resolve($bare);

        if ($addresses === []) {
            throw ValidationException::withMessages(['url' => __("Couldn't find :host.", ['host' => $host])]);
        }

        if (! config('sandbox.ollama_private_servers')) {
            foreach ($addresses as $address) {
                if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                    throw ValidationException::withMessages([
                        'url' => __('Use a public address for your :server: your sandboxes run on a server and can\'t reach private networks.', ['server' => $this->serverName()]),
                    ]);
                }
            }
        }

        return str_contains($addresses[0], ':') ? "[{$addresses[0]}]" : $addresses[0];
    }

    /**
     * @return list<string>
     */
    protected function resolve(string $host): array
    {
        return gethostbynamel($host) ?: [];
    }
}
