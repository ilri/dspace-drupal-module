<?php

namespace Drupal\cgspace_importer;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\TransferStats;
use Psr\Http\Message\ResponseInterface;
use Drupal\Core\DependencyInjection\DependencySerializationTrait;

Class CGSpaceProxyBase {

  use DependencySerializationTrait;

  protected $endpoint;
  protected ClientInterface $httpClient;
  protected ImmutableConfig $configuration;
  protected LoggerChannelInterface|LoggerChannelFactoryInterface $logger;

  public function __construct($endpoint, ConfigFactoryInterface $configFactory, ClientInterface $httpClient, LoggerChannelInterface|LoggerChannelFactoryInterface $loggerFactory) {
    $this->configuration = $configFactory->get('cgspace_importer.settings.general');
    $this->endpoint = empty($endpoint)? $this->configuration->get('endpoint') : $endpoint;
    $this->httpClient = $httpClient;
    $this->logger = $loggerFactory;
  }

  /**
   * Direct callers of the 2.0 constructor may still supply a logger factory.
   */
  protected function logger(): LoggerChannelInterface {
    return $this->logger instanceof LoggerChannelFactoryInterface
      ? $this->logger->get('cgspace_importer')
      : $this->logger;
  }

  public static function create(ContainerInterface $container): static {
    $configFactory = $container->get('config.factory');
    $configuration = $configFactory->get('cgspace_importer.settings.general');
    return new static(
      $configuration->get('endpoint') ?? '',
      $configFactory,
      $container->get('http_client'),
      $container->get('logger.channel.cgspace_importer'),
    );
  }

  /**
   * Reads a JSON response or throws if the request or decoding failed.
   */
  protected function getJsonData(string $url): array {
    $data = json_decode($this->getData($url), TRUE, 512, JSON_THROW_ON_ERROR);
    if (!is_array($data)) {
      throw new \UnexpectedValueException('Expected a JSON object or array from CGSpace.');
    }
    return $data;
  }

  /**
   * Reads an XML response or throws if the request or parsing failed.
   */
  protected function getXMLData(string $url): \SimpleXMLElement {
    $xml = simplexml_load_string($this->getData($url), \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    if ($xml === FALSE) {
      throw new \UnexpectedValueException('CGSpace returned malformed sitemap XML.');
    }
    return $xml;
  }


  /**
   * Load Data from URL with JSON endpoint and return them as array
   *
   * @param string $url
   * The url where to make the http call
   * @return mixed|void
   * the result array
   */
  protected function getDataBitstream(string $url) {

    try {
      return json_decode($this->getData($url), TRUE);
    }
    catch (RequestException $ex) {
      if ($ex->hasResponse() && $ex->getResponse()->getStatusCode() == 401) {
        $this->logger()->warning('401 Error while trying to get bitstream URL: @url', ['@url' => $url]);
      }
      else {
        $this->logger()->error('Error getting Item Bitstream: @message', [
            '@message' => $ex->getMessage()
          ]);
      }
      return [];
    }
  }

  /**
   * Returns the response body of a successful request.
   */
  private function getData(string $url): string {
    return $this->request($url)->getBody()->getContents();
  }

  /**
   * A sink lets the HTTP handler spool sitemap XML directly to disk.
   */
  protected function request(string $url, array $options = []): ResponseInterface {
    $request = CGSpaceRequest::get($this->httpClient, $url, $options + [
      'headers' => [
        'User-Agent' => $this->configuration->get('importer') . ' Publications Importer BOT',
      ],
      'on_stats' => function (TransferStats $stats) {
        if ($this->configuration->get('debug')) {
          $this->logger()->notice('[@time] CGSpace request to @uri.', [
            '@uri' => $stats->getEffectiveUri(),
            '@time' => $stats->getTransferTime(),
          ]);
        }
      },
    ]);
    if ($request->getStatusCode() !== 200) {
      throw new \UnexpectedValueException('Unexpected CGSpace HTTP status ' . $request->getStatusCode());
    }
    return $request;
  }
}
