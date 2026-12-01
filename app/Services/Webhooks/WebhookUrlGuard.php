<?php
namespace App\Services\Webhooks;

use App\Core\Config;

/**
 * Decides whether a webhook URL may be called, and which IP address to call.
 *
 * Only http/https on an allowed port, never localhost or our own site, and every address the
 * host resolves to must be public (no private, loopback, link-local or reserved ranges). The
 * sender connects to the IP checked here, so a DNS answer can't change between check and call.
 * Plugin 1 runs a matching check when the URL is saved (mytemp_is_valid_webhook_url()).
 */
class WebhookUrlGuard
{
    /**
     * @return array{host:string, port:int, ip:string} Where to connect.
     * @throws \InvalidArgumentException With the reason the URL is refused.
     */
    public function resolve(string $url): array
    {
        $url   = trim($url);
        $parts = parse_url($url);
        if ($parts === false || empty($parts['scheme']) || empty($parts['host'])) {
            throw new \InvalidArgumentException('Not a valid URL.');
        }

        $scheme = strtolower($parts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new \InvalidArgumentException('Only http and https URLs are allowed.');
        }

        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        if (!in_array($port, (array) Config::get('webhooks.allowed_ports', [80, 443]), true)) {
            throw new \InvalidArgumentException("Port {$port} is not allowed.");
        }

        $host = strtolower(trim($parts['host'], '[]'));
        $ownHost = strtolower((string) parse_url((string) get_settings_option('home'), PHP_URL_HOST));
        if ($host === 'localhost' || str_ends_with($host, '.localhost') || ($ownHost !== '' && $host === $ownHost)) {
            throw new \InvalidArgumentException('Webhooks cannot point to this site or to localhost.');
        }

        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : $this->lookup($host);
        if (empty($ips)) {
            throw new \InvalidArgumentException("The host {$host} could not be resolved.");
        }

        foreach ($ips as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw new \InvalidArgumentException("The host {$host} points to a private or reserved address.");
            }
        }

        return ['host' => $host, 'port' => $port, 'ip' => $ips[0]];
    }

    /** IPv4 and IPv6 addresses of a host name. */
    protected function lookup(string $host): array
    {
        $ips = [];
        $records = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];
        foreach ($records as $record) {
            if (!empty($record['ip'])) {
                $ips[] = $record['ip'];
            } elseif (!empty($record['ipv6'])) {
                $ips[] = $record['ipv6'];
            }
        }
        if (empty($ips)) {
            $ips = @gethostbynamel($host) ?: [];
        }
        return array_values(array_unique($ips));
    }
}
