<?php

namespace App\Http\Middleware;

use App\Http\TrustedProxies;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * Holt die Besucher-IP aus CF-Connecting-IP (23.12.2026).
 *
 * Der Coolify-Proxy (Traefik) vertraut Cloudflare nicht und ÜBERSCHREIBT
 * X-Forwarded-For mit der Adresse, von der er die Verbindung bekommt — dem
 * Cloudflare-Knoten. Die echte Adresse steht dann nur noch in
 * CF-Connecting-IP (im Live-Log nachgesehen: REMOTE 10.0.1.4, XFF = 104.22.x).
 *
 * Gelesen wird der Kopf nur, wenn alles zusammenpasst: die Verbindung kommt
 * aus dem internen Netz (Traefik) und Traefik meldet als Gegenstelle genau
 * eine Cloudflare-Adresse. Dann kam die Anfrage wirklich über Cloudflare, und
 * Cloudflare setzt CF-Connecting-IP selbst (ein mitgeschickter wird ersetzt).
 * Wer am Cloudflare vorbei direkt anfragt, steht selbst in X-Forwarded-For —
 * sein CF-Connecting-IP zählt dann nicht.
 *
 * Läuft vor TrustProxies und setzt X-Forwarded-For auf „Besucher, Cloudflare“,
 * den Rest erledigt TrustProxies wie gewohnt.
 */
class CloudflareClientIp
{
    public function handle(Request $request, Closure $next): Response
    {
        $remote = (string) $request->server('REMOTE_ADDR');
        $forwarded = trim((string) $request->headers->get('X-Forwarded-For'));
        $client = trim((string) $request->headers->get('CF-Connecting-IP'));

        if ($remote !== '' && $forwarded !== '' && ! str_contains($forwarded, ',')
            && filter_var($client, FILTER_VALIDATE_IP)
            && IpUtils::checkIp($remote, TrustedProxies::PRIVATE)
            && IpUtils::checkIp($forwarded, TrustedProxies::CLOUDFLARE)) {
            $request->headers->set('X-Forwarded-For', $client.', '.$forwarded);
        }

        return $next($request);
    }
}
