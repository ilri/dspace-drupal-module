<?php

namespace Drupal\cgspace_lab;

use GuzzleHttp\Middleware;
use GuzzleHttp\TransferStats;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Restricts benchmark traffic and measures every transfer, including redirects.
 */
final class Transport {
  public function __invoke(): callable {
    return static function (callable $next): callable {
      return static function (RequestInterface $request, array $options) use ($next) {
        $uri = $request->getUri();
        $origin = $uri->getScheme() . '://' . $uri->getAuthority();
        $allowed = getenv('CGSPACE_BENCH_ORIGIN') ?: 'http://127.0.0.1:18172';
        if ($origin !== $allowed || $request->getMethod() !== 'GET') {
          throw new \RuntimeException('Unexpected benchmark HTTP origin or method.');
        }
        $path = $uri->getPath();
        $kind = str_contains($path, 'sitemap') ? 'sitemap' : (str_contains($path, '/search/') ? 'search' : (str_contains($path, '/items/') ? 'detail' : 'file'));
        $original = $options['on_stats'] ?? NULL;
        $options['on_stats'] = static function (TransferStats $stats) use ($original, $kind) {
          if ($original) {
            $original($stats);
          }
          if (isset($GLOBALS['cg_profile'])) {
            $stat = &$GLOBALS['cg_profile']['http'][$kind];
            $stat ??= ['count' => 0, 'seconds' => 0.0];
            $stat['count']++;
            $stat['seconds'] += $stats->getTransferTime();
          }
        };
        if (class_exists(\Drupal\cgspace_importer\CGSpaceRequest::class)) {
          return $next($request, $options);
        }
        // The stage transport is serial. Respect delta-seconds and HTTP dates.
        $retry = Middleware::retry(
          static fn ($attempt, $req, ?ResponseInterface $res) => $attempt < 3 && $res && in_array($res->getStatusCode(), [429, 503], TRUE),
          static function ($attempt, ?ResponseInterface $res): int {
            $header = $res?->getHeaderLine('Retry-After') ?? '';
            $delay = ctype_digit($header) ? (int) $header : ($header ? strtotime($header) - time() : 2 ** $attempt);
            return max(1, $delay) * 1000;
          }
        );
        return $retry($next)($request, $options);
      };
    };
  }
}
