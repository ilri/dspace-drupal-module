<?php

namespace Drupal\cgspace_importer;

use Drupal\Component\Uuid\Uuid;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;

Class CGSpaceProxy extends CGSpaceProxyBase {

  use StringTranslationTrait;

  /**
   * Calls the CGSpace discover API making the query for just 1 item
   * for the passed collection UUID and returns the total amount of items
   *
   * @param string $collection_uuid
   * The collection UUID
   * @param string $searchQuery
   * The search query for CGSpace discover API
   * @return int
   * the total amount of items returned by the CGSpace API
   */
  public function countCollectionItems(string $collection_uuid, string $searchQuery = ''): int {
    $result = $this->searchPage($collection_uuid, $searchQuery, 0, 1);
    return $result['page']['totalElements'];
  }

  /**
   * Reads a Discover page and verifies it against the pagination metadata.
   */
  private function searchPage(string $collection, string $query, int $page, int $size): array {
    $parameters = ['dsoType' => 'item', 'size' => $size, 'page' => $page];
    if ($collection !== '') {
      $parameters['scope'] = $collection;
    }
    if ($query !== '') {
      $parameters['query'] = $query;
    }
    $url = Url::fromUri("$this->endpoint/server/api/discover/search/objects", ['query' => $parameters]);
    $response = $this->getJsonData($url->toString());
    $result = $response['_embedded']['searchResult'] ?? [];
    $pagination = $result['page'] ?? [];
    $total = $pagination['totalElements'] ?? NULL;
    if (!is_int($total) || $total < 0 || (array_key_exists('number', $pagination) && $pagination['number'] !== $page)) {
      throw new \UnexpectedValueException("Invalid CGSpace search metadata for page $page.");
    }
    if ($size < 1 || (array_key_exists('totalPages', $pagination) && $pagination['totalPages'] !== (int) ceil($total / $size))) {
      throw new \UnexpectedValueException("Inconsistent CGSpace page count for page $page.");
    }
    // HAL may omit the embedded list entirely for a genuine empty result.
    $embedded = array_key_exists('_embedded', $result) ? $result['_embedded'] : [];
    if (!is_array($embedded)) {
      throw new \UnexpectedValueException("Invalid CGSpace search results for page $page.");
    }
    $objects = array_key_exists('objects', $embedded) ? $embedded['objects'] : [];
    $expected = min($size, max(0, $total - $page * $size));
    if (!is_array($objects) || !array_is_list($objects) || count($objects) !== $expected) {
      throw new \UnexpectedValueException("Incomplete CGSpace search results for page $page.");
    }
    return $result;
  }

  /**
   * Get the list of communities from CGSpace API
   * and returns it as an array indexed by UUID ready for creating FormApi Checkboxes
   *
   * @return array
   * an array of communities by uuids => name
   */
  public function getCommunities(): array {
    $result = array();

    try {
      $communities = $this->getJsonData($this->endpoint . '/server/api/core/communities/search/top?size=100');

      foreach ($communities["_embedded"]["communities"] as $community) {
        $result[(string)$community["uuid"]] = (string)$community["name"] . ' <strong>(' . (string)$community["archivedItemsCount"] . ')</strong>';
      }
    }
    catch(\Exception $ex) {
      $this->logger()->error(
        t("Error getting communities: @message", [
            "@message" => $ex->getMessage(),
          ]
        )
      );
    }

    return $result;
  }

  /**
   * Recursive function to get subcommunities from CGSpace API
   *
   * @param string $community
   * the parent community UUID
   * @return array
   * the subcommunities array indexed by UUID
   */
  public function getSubCommunities(string $community): array {
    $result = [];

    try {
      $communities = $this->getJsonData("$this->endpoint/server/api/core/communities/$community/subcommunities?size=100");

      foreach ($communities["_embedded"]["subcommunities"] as $subCommunity) {
        if(!empty($subCommunity))
          $result[(string)$subCommunity["uuid"]] = (string)$subCommunity["name"] . ' <strong>(' . (string)$subCommunity["archivedItemsCount"] . ')</strong>';
      }
    }
    catch(\Exception $ex) {
      $this->logger()->error(
        t("Error getting sub-communities for community @community: @message", [
            "@community" => $community,
            "@message" => $ex->getMessage(),
          ]
        )
      );
    }

    return $result;
  }

  /**
   * Get the list of collections for a passed community from CGSpace API
   * and returns it as an indexed by UUID array ready for FormAPI checkboxes
   *
   * @param string $community
   * The community UUID
   * @return array
   * The array of collections indexed by UUID ready for FormAPI Checkboxes
   */
  public function getCollections(string $community): array {

    $result = [];

    try {
      $collections = $this->getJsonData("$this->endpoint/server/api/core/communities/$community/collections?size=1000");

      //extract communities result array
      foreach ($collections["_embedded"]["collections"] as $collection) {
        $result[(string)$collection["uuid"]] = (string)$collection["name"] . ' <strong>(' . $collection["archivedItemsCount"] . ')</strong> ' . $this->formatPlural((string)$collection["archivedItemsCount"], t('item'), t('items'));
      }
    }
    catch(\Exception $ex) {
      $this->logger()->error(
        t("Error getting collections for community @community: @message", [
            "@community" => $community,
            "@message" => $ex->getMessage(),
          ]
        )
      );
    }

    return $result;
  }

  /**
   * Get the community name from UUID using the CGSpace API if it's not available in cache
   *
   * @param string $community
   * the CGSpace Community UUID
   * @return string
   * The CGSpace Community name
   */
  public function getCommunityName(string $community): string {


    $result = \Drupal::config("cgspace_importer.settings.communities")->get($community);

    if(is_null($result)) {

      try {
        $community = $this->getJsonData($this->endpoint . '/server/api/core/communities/' . $community);


        $result = (string)$community["name"];
      } catch (\Exception $ex) {
        $this->logger()->error(
          t("Error getting name for community @community: @message", [
              "@community" => $community,
              "@message" => $ex->getMessage(),
            ]
          )
        );
      }

    }

    return $result ?? '';

  }

  /**
   * Build the query for CGSpace discover API from passed parameters
   * and returns the Json result
   *
   * @param $collection
   * The optional collection UUID user for scope
   * @param $searchQuery
   * The optional API URL parameter query
   * @param $page
   * The optional page index number for the query
   * @param $result
   * The result array with returned data from API
   * @return array
   * The result array with returned data from API
   */
  public function getPagedItemsByQuery(string $collection = '', string $searchQuery = '', int $page = 0, array $result = [], ?int $expectedTotal = NULL): array {
    return array_merge($result, $this->discoverPage($collection, $searchQuery, $page, $expectedTotal)['uuids']);
  }

  /**
   * Returns only the identities needed for this page and its advertised total.
   */
  public function discoverPage(string $collection, string $query, int $page, ?int $expectedTotal): array {
    $size = (int) $this->configuration->get('page_size');
    $result = $this->searchPage($collection, $query, $page, $size);
    $total = $result['page']['totalElements'];
    if ($expectedTotal !== NULL && $total !== $expectedTotal) {
      throw new \UnexpectedValueException("CGSpace search total changed while reading page $page.");
    }
    $uuids = [];
    $invalid = [];
    foreach ($result['_embedded']['objects'] ?? [] as $offset => $object) {
      $uuid = $object['_embedded']['indexableObject']['uuid'] ?? NULL;
      if (is_string($uuid) && Uuid::isValid(strtolower($uuid))) {
        $uuids[] = $uuid;
      }
      else {
        $invalid[] = $offset + 1;
      }
    }
    return ['uuids' => $uuids, 'total' => $total, 'invalid' => $invalid];
  }

  /**
   * Load the item with UUID passed as argument from CGSpace API
   *
   * @param string $item
   * the item UUID to load
   * @return array
   * The full data structure returned from the CGSpace API in a PHP array
   */
  public function getItem(string $item): array {
    try {
      return $this->itemDetail($item);
    }
    catch (\Exception $ex) {
      $this->logger()->error('Error getting item @item: @message', [
        '@item' => $item,
        '@message' => $ex->getMessage(),
      ]);
    }
    return [];
  }

  /** Read details, preserving the cause of a failed batch request. */
  public function itemDetail(string $item): array {
    $data = $this->getJsonData("$this->endpoint/server/api/core/items/$item?embed=bundles/bitstreams,owningCollection,mappedCollections/parentCommunity");
    if (!$data) {
      throw new \UnexpectedValueException('Empty CGSpace item detail.');
    }
    return $this->getItemCollectionsAndCommunities($this->getItemBitstreams($data));
  }

  /**
   * Load the list of items from endpoint sitemap
   *
   * @return array
   * The array of items loaded from the sitemap index
   */
  public function getItemsFromSitemap(): array {
    return iterator_to_array($this->sitemapItems(), FALSE);
  }

  /**
   * Yields item UUIDs in source order, including occurrences on multiple pages.
   */
  public function sitemapItems(?callable $onDocument = NULL, ?callable $onError = NULL): \Generator {
    $document = 0;
    $index = "$this->endpoint/sitemap_index.xml";
    try {
      foreach ($this->sitemapLocations($index, 'sitemapindex', 'sitemap') as $page) {
        if ($onDocument !== NULL) {
          $onDocument(++$document);
        }
        try {
          foreach ($this->sitemapLocations($page, 'urlset', 'url') as $location) {
            $path = rtrim((string) parse_url($location, PHP_URL_PATH), '/');
            if (preg_match('~/items(?:/([^/]+))?$~i', $path, $matches)) {
              if (!Uuid::isValid(strtolower($matches[1] ?? ''))) {
                $error = new \UnexpectedValueException('A CGSpace sitemap item has an invalid UUID.');
                if (!$onError) {
                  throw $error;
                }
                $onError($page, $error);
                continue;
              }
              yield $matches[1];
            }
          }
        }
        catch (\GuzzleHttp\Exception\GuzzleException | \UnexpectedValueException $error) {
          if (!$onError) {
            throw $error;
          }
          $onError($page, $error);
        }
      }
    }
    catch (\GuzzleHttp\Exception\GuzzleException | \UnexpectedValueException $error) {
      if (!$onError) {
        throw $error;
      }
      $onError($index, $error);
    }
  }

  /**
   * Yields locations from a complete sitemap index or URL set.
   */
  private function sitemapLocations(string $url, string $root, string $entryName): \Generator {
    $path = tempnam(sys_get_temp_dir(), 'cgspace-xml-');
    if ($path === FALSE) {
      throw new \RuntimeException('Cannot spool the CGSpace sitemap.');
    }
    // Buffer validated locations on disk for large documents. A malformed
    // closing entry must not publish earlier entries from the same document.
    $locations = new \SplTempFileObject();
    $reader = new \XMLReader();
    $previous = libxml_use_internal_errors(TRUE);
    try {
      $this->request($url, ['sink' => $path]);
      libxml_clear_errors();
      if (!$reader->open($path, NULL, LIBXML_NONET)) {
        throw new \UnexpectedValueException("Cannot read CGSpace $root.");
      }
      $namespace = NULL;
      $complete = FALSE;
      $location = NULL;
      while ($reader->read()) {
        $type = $reader->nodeType;
        if ($type === \XMLReader::DOC_TYPE) {
          throw new \UnexpectedValueException("Unexpected document type in CGSpace $root.");
        }
        if ($type === \XMLReader::ELEMENT && $reader->depth === 0) {
          $namespace = $reader->namespaceURI;
          if ($reader->localName !== $root || !in_array($namespace, ['', 'http://www.sitemaps.org/schemas/sitemap/0.9'], TRUE)) {
            throw new \UnexpectedValueException("Expected a CGSpace $root document.");
          }
          $complete = $reader->isEmptyElement;
        }
        elseif ($type === \XMLReader::ELEMENT && $reader->depth === 1) {
          if ($reader->localName !== $entryName || $reader->namespaceURI !== $namespace || $reader->isEmptyElement) {
            throw new \UnexpectedValueException("Invalid entry in CGSpace $root.");
          }
          $location = NULL;
        }
        elseif ($type === \XMLReader::ELEMENT && $reader->depth === 2 && $reader->localName === 'loc' && $reader->namespaceURI === $namespace) {
          if ($location !== NULL) {
            throw new \UnexpectedValueException("Duplicate location in CGSpace $root.");
          }
          $location = trim($reader->readString());
        }
        elseif ($type === \XMLReader::END_ELEMENT && $reader->depth === 1) {
          if (!$location || preg_match('/[\x00-\x20]/', $location) || !parse_url($location, PHP_URL_HOST)) {
            throw new \UnexpectedValueException("Invalid location in CGSpace $root.");
          }
          if ($locations->fwrite($location . "\n") !== strlen($location) + 1) {
            throw new \RuntimeException('Cannot spool CGSpace sitemap locations.');
          }
        }
        elseif ($type === \XMLReader::END_ELEMENT && $reader->depth === 0) {
          $complete = TRUE;
        }
        elseif ($reader->depth === 1 && in_array($type, [\XMLReader::TEXT, \XMLReader::CDATA], TRUE) && trim($reader->value) !== '') {
          throw new \UnexpectedValueException("Unexpected content in CGSpace $root.");
        }
      }
      if (!$complete || libxml_get_last_error() !== FALSE) {
        throw new \UnexpectedValueException("Incomplete CGSpace $root document.");
      }
    }
    finally {
      $reader->close();
      libxml_clear_errors();
      libxml_use_internal_errors($previous);
      unlink($path);
    }
    $locations->rewind();
    while (!$locations->eof()) {
      $location = rtrim($locations->fgets(), "\n");
      if ($location !== '') {
        yield $location;
      }
    }
  }

  /**
   * Searches for bitstream Thumbnail and PDF and add them to item as root elements to avoid not supported jsonpath expressions no migrate importer
   *
   * @param array $item
   * the item associative array
   * @return array
   * the item associative array with picture and attachment root elements
   */
  private function getItemBitstreams(array $item): array {

    try {
      if (isset($item['_embedded']['bundles']['_embedded']['bundles'])) {
        foreach ($item['_embedded']['bundles']['_embedded']['bundles'] as $bundle) {
          if (isset($bundle['_embedded']['bitstreams']['_embedded']['bitstreams'])) {
            foreach ($bundle['_embedded']['bitstreams']['_embedded']['bitstreams'] as $bitstream) {
              if (isset($bitstream['bundleName']) && ($bitstream['bundleName'] === 'THUMBNAIL')) {
                if (isset($bitstream['_links']['content']['href'])) {
                  $item['picture'] = [
                    'name' => $bitstream['name'],
                    'uri' => $bitstream['_links']['content']['href']
                  ];
                }
              }
              if (isset($bitstream['bundleName']) && ($bitstream['bundleName'] === 'ORIGINAL')) {
                if (isset($bitstream['_links']['content']['href'])) {
                  $item['attachment'] = [
                    'name' => $bitstream['name'],
                    'uri' => $bitstream['_links']['content']['href']
                  ];
                }
              }

            }
          }
        }
      }
    } catch (\Exception $ex) {
      print $ex->getMessage();
    }
    return $item;
  }

  private function getItemCollectionsAndCommunities(array $item): array {
    $item['collections'] = [];
    $item['communities'] = [];
    try {
      if(isset($item['_embedded']['owningCollection'])) {
        $item['collections'][] = $item['_embedded']['owningCollection']['name'];
        if(isset($item['_embedded']['owningCollection']['_embedded']['parentCommunity'])) {
          $item['communities'][] = $item['_embedded']['owningCollection']['_embedded']['parentCommunity']['name'];
        }
      }
      if (isset($item['_embedded']['mappedCollections']['_embedded']['mappedCollections'])) {
        foreach ($item['_embedded']['mappedCollections']['_embedded']['mappedCollections'] as $collection) {
          if (isset($collection['name'])) {
            if(!in_array($collection['name'], $item['collections'])) {
              $item['collections'][] = $collection['name'];
            }
            if(isset($collection['_embedded']['parentCommunity'])) {
              if(!in_array($collection['_embedded']['parentCommunity']['name'], $item['communities'])) {
                $item['communities'][] = $collection['_embedded']['parentCommunity']['name'];
              }
            }
          }
        }
      }
    } catch (\Exception $ex) {
      print $ex->getMessage();
    }
    return $item;
  }

}
