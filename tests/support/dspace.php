<?php

// Local HTTP boundary shared by Drupal, Drush and its batch workers.
if (PHP_SAPI !== 'cli-server' || !getenv('CGSPACE_TEST_ROOT')) {
  http_response_code(404);
  return;
}
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (!preg_match('~^/([a-f0-9]{24})(/.*)$~D', $path, $parts)) {
  http_response_code(404);
  return;
}
[, $scenario, $route] = $parts;
$file = getenv('CGSPACE_TEST_ROOT') . '/fixtures/' . $scenario . '.json';
if (!is_file($file)) {
  http_response_code(404);
  return;
}
file_put_contents($file . '.requests', $route . PHP_EOL, FILE_APPEND | LOCK_EX);
$data = json_decode(file_get_contents($file), TRUE, 512, JSON_THROW_ON_ERROR);
$base = 'http://127.0.0.1:' . $_SERVER['SERVER_PORT'] . '/' . $scenario;
$items = $data['items'];
$pages = $data['sitemaps'] ?? [array_keys($items)];
$pageRoute = $route . '?page=' . ($_GET['page'] ?? 0);
$scopeRoute = $route . '?scope=' . ($_GET['scope'] ?? '');
$errorRoute = isset($data['errors'][$scopeRoute]) ? $scopeRoute : $pageRoute;
$specificPage = $scopeRoute . '&page=' . ($_GET['page'] ?? 0);
if (isset($data['errors'][$specificPage])) {
  $errorRoute = $specificPage;
}
if (!isset($data['errors'][$errorRoute])) {
  $errorRoute = $route;
}
if (isset($data['errors'][$errorRoute])) {
  $error = $data['errors'][$errorRoute];
  file_put_contents($file . '.errors', $errorRoute . PHP_EOL, FILE_APPEND | LOCK_EX);
  http_response_code($error['status']);
  if (isset($error['retry_after'])) {
    header('Retry-After: ' . $error['retry_after']);
  }
  echo $error['body'];
  return;
}
header('Content-Type: application/json');
if ($route === '/server/api/discover/search/objects') {
  $scope = $_GET['scope'] ?? '';
  $filter = $_GET['query'] ?? '';
  $since = NULL;
  $identity = NULL;
  if (preg_match('/^search\.resourceid:"([a-fA-F0-9-]+)"$/D', $filter, $match)) {
    $identity = strtolower($match[1]);
  }
  elseif ($filter !== '') {
    if (!preg_match('/^lastModified:\[(.+) TO \*\]$/', $filter, $matches) || strtotime($matches[1]) === FALSE) {
      http_response_code(400);
      echo '{"error":"Invalid search interval"}';
      return;
    }
    $since = strtotime($matches[1]);
  }
  $matches = [];
  foreach ($items as $uuid => $record) {
    if (($identity === NULL || strtolower($uuid) === $identity) && ($scope === '' || in_array($scope, $record['collections'], TRUE))
        && ($since === NULL || strtotime($record['modified']) >= $since)) {
      $matches[] = ['_embedded' => ['indexableObject' => $record['indexable'] ?? ['uuid' => $uuid]]];
    }
  }
  $size = max(1, (int) ($_GET['size'] ?? 20));
  $page = max(0, (int) ($_GET['page'] ?? 0));
  $response = json_decode(file_get_contents(__DIR__ . '/../fixtures/search.json'), TRUE, 512, JSON_THROW_ON_ERROR);
  $response['_embedded']['searchResult']['page'] = ['totalElements' => count($matches), 'size' => $size, 'number' => $page, 'totalPages' => (int) ceil(count($matches) / $size)];
  $response['_embedded']['searchResult']['_embedded']['objects'] = array_slice($matches, $page * $size, $size);
}
elseif (preg_match('~^/server/api/core/items/([^/]+)$~', $route, $matches) && isset($items[$matches[1]])) {
  $record = $items[$matches[1]];
  if (isset($record['concurrent_change'])) {
    // Model a change to an already-read item before this request can finish.
    $change = $record['concurrent_change'];
    $data['items'][$change['uuid']]['item']['name'] = $change['title'];
    $data['items'][$change['uuid']]['modified'] = gmdate('Y-m-d\TH:i:s\Z');
    unset($data['items'][$matches[1]]['concurrent_change']);
    file_put_contents($file . '.tmp', json_encode($data, JSON_THROW_ON_ERROR));
    rename($file . '.tmp', $file);
    // DSpace checkpoints have one-second precision.
    sleep(2);
  }
  $response = $record['item'];
}
elseif ($route === '/sitemap_index.xml' || preg_match('~^/sitemap-(\d+)\.xml$~', $route, $matches)) {
  header('Content-Type: application/xml');
  if ($route === '/sitemap_index.xml') {
    echo '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
    foreach (array_keys($pages) as $index) {
      echo '<sitemap><loc>' . $base . '/sitemap-' . $index . '.xml</loc></sitemap>';
    }
    echo '</sitemapindex>';
  }
  else {
    echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
    foreach ($pages[$matches[1]] ?? [] as $uuid) {
      echo '<url><loc>' . $base . '/items/' . rawurlencode($uuid) . '</loc></url>';
    }
    echo '</urlset>';
  }
  return;
}
elseif ($route === '/content/cover.png') {
  header('Content-Type: image/png');
  readfile(__DIR__ . '/../fixtures/cover.png');
  return;
}
elseif ($route === '/server/api/core/communities/search/top') {
  $response = ['_embedded' => ['communities' => $data['top']]];
}
elseif (preg_match('~^/server/api/core/communities/([^/]+)/(subcommunities|collections)$~', $route, $matches)) {
  $response = ['_embedded' => [$matches[2] => $data[$matches[2]][$matches[1]] ?? []]];
}
elseif (preg_match('~^/server/api/core/communities/([^/]+)$~', $route, $matches)) {
  foreach (array_merge($data['top'], ...array_values($data['subcommunities'])) as $community) {
    if ($community['uuid'] === $matches[1]) {
      $response = $community;
      break;
    }
  }
}
if (!isset($response)) {
  http_response_code(404);
  $response = ['error' => 'Unknown fixture resource'];
}
echo str_replace('{endpoint}', $base, json_encode($response, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
