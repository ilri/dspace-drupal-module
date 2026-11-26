<?php

namespace Drupal\cgspace_importer;

use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Config\ImmutableConfig;

class NodeImporter {

  private ImmutableConfig $config;
  private NodeImporterProcessorManager $pluginManager;
  private Connection $connection;
  private LoggerChannelInterface $logger;

  public function __construct(private readonly ?\Closure $onThumbnailError = NULL)
  {
    $this->config = \Drupal::config('cgspace_importer.mappings');
    $this->pluginManager = \Drupal::service('plugin.manager.cgspace_importer.processors');
    $this->connection = \Drupal::database();
    $this->logger = \Drupal::service('logger.channel.cgspace_importer');
  }

  /**
   * The importer has no persistent state. The thumbnail callback is per block.
   */
  public function __serialize(): array {
    return [];
  }

  /**
   * Restores dependencies for queued batches, including those from 2.0.0.
   */
  public function __unserialize(array $data): void {
    $this->__construct();
  }

  /**
   * Create a Node from passed array using the process plugins and mappings configuration
   *
   * @param array $item
   * The array with raw data returned by CGSpace API
   * @return void
   */
  public function add(array $item): void {
    $this->saveItem($item);
  }

  /**
   * Update the passed Node with item array passed as argument using the process plugins and mappings configuration
   *
   * @param array $item
   * The array with raw data returned by CGSpace API
   * @return void
   */
  public function update(NodeInterface $node, array $item): void {
    $this->saveItem($item, $node);
  }

  /**
   * Checks the UUID in the detail and identifies rejected requests in the log.
   */
  public function validateItemUuid(array $item, ?string $requestedUuid = NULL): bool {
    $uuid = $item['uuid'] ?? NULL;
    if (is_string($uuid) && preg_match('/\S/u', $uuid) === 1) {
      return TRUE;
    }

    $this->logger->error('Skipped CGSpace publication because its detail is missing the UUID (requested UUID @uuid).', [
      '@uuid' => $requestedUuid ?? 'unknown',
    ]);
    return FALSE;
  }

  /**
   * Saves the mapped fields and reports the outcome to the batch.
   */
  public function saveItem(array $item, ?NodeInterface $node = NULL): bool {
    if (!$this->validateItemUuid($item)) {
      return FALSE;
    }
    try {
      $data = $this->getNodeData($item);
      if ($node === NULL) {
        $node = Node::create([
          'type' => $this->config->get('content_type'),
          'uid' => 1,
          'status' => TRUE,
          'langcode' => 'und',
        ] + $data);
      }
      else {
        foreach ($data as $field_name => $field_value) {
          $node->set($field_name, $field_value);
        }
      }
      $node->save();
      return TRUE;
    }
    catch (\Exception $ex) {
      $this->logger->error('Unable to save item @item. @error', [
        '@item' => $item['uuid'] ?? '',
        '@error' => $ex->getMessage(),
      ]);
      return FALSE;
    }
  }

  /**
   * @param array $item
   * @return array
   */
  private function getNodeData(array $item):array {
    $data = [];
    $configuration = [];

    foreach($this->config->get('mappings') as $mapping) {
      if(isset($mapping['process'])) {
        $plugin_name = $mapping['process']['plugin'];
        $configuration = $mapping['process'];
      }
      else {
        $plugin_name = 'default';
      }
      $plugin_definition = $this->pluginManager->getDefinition('cgspace_processor_' . $plugin_name);
      if ($plugin_name === 'image' && isset($this->onThumbnailError)) {
        $configuration['on_thumbnail_error'] = $this->onThumbnailError;
      }
      $plugin = $this->pluginManager->createInstance($plugin_definition['id'], $configuration);
      if(!empty($field = $plugin->process($mapping['source'], $mapping['target'], $item))) {
        $data += $field;
      }
    }

    //$this->logger->notice(t("Processing @item", ['@item' => $item['name']]));

    return $data;
  }

  /**
   * Resolves existing publications for one block, including unpublished nodes.
   */
  public function nodeIdsForUuids(array $uuids): array {
    if (!$uuids) {
      return [];
    }
    $field = $this->config->get('uuid_field');
    $column = $field . '_value';
    $query = $this->connection->select('node__' . $field, 'f');
    $query->fields('f', [$column, 'entity_id'])
      ->condition('bundle', $this->config->get('content_type'))
      ->condition('deleted', 0)->condition($column, array_unique($uuids), 'IN')
      ->orderBy('entity_id');
    $ids = [];
    foreach ($query->execute() as $row) {
      $ids[strtolower($row->$column)] ??= (int) $row->entity_id;
    }
    return $ids;
  }

  /**
   * Check that Node with uuid_field equal to UUID passed as argument exists
   * @param $uuid
   * the UUID of the Node to check
   * @return bool
   * true if it exists false otherwise
   */
  public function exists(string $uuid):bool {

    $query = $this->connection->select('node__'.$this->config->get('uuid_field'), 'f');
    $query->join('node_field_data', 'n', 'n.nid = f.entity_id');
    $query->fields('f', [$this->config->get('uuid_field').'_value']);
    $query->condition('n.type', $this->config->get('content_type'));
    $query->condition('f.'.$this->config->get('uuid_field').'_value', $uuid);

    return !empty($query->execute()->fetchCol());
  }

  /**
   * Load Node with uuid_field equal to UUID passed as argument
   *
   * @param $uuid
   * the UUID of the Node to load
   * @return mixed
   */
  public function get($uuid):mixed {
    $nodes = \Drupal::entityTypeManager()->getStorage('node')->loadByProperties([
      'type' => $this->config->get('content_type'),
      $this->config->get('uuid_field') => $uuid
    ]);

    return reset($nodes);
  }

  /**
   * Deletes published nodes of the configured content type matching the CGSpace UUIDs.
   *
   * @param $uuids
   * the array of nodes with uuid field equal to passed uuids
   * @param $context
   * the Batch process context
   * @return bool
   * true if nodes are deleted false otherwise
   */
  public function delete(array $uuids, array &$context): bool {
    return $this->deletePublishedNodes($uuids, $context) > 0;
  }

  /**
   * Returns the number of matching nodes removed from storage.
   */
  public function deletePublishedNodes(array $uuids, array &$context): int {
    try {

      $nids = \Drupal::entityQuery('node')
        ->accessCheck(FALSE)
        ->condition('type', $this->config->get('content_type'))
        ->condition('status', NodeInterface::PUBLISHED)
        ->condition($this->config->get('uuid_field'), $uuids, 'IN')
        ->execute();

      $storage = \Drupal::entityTypeManager()->getStorage('node');
      if (!empty($nids) && ($nodes = $storage->loadMultiple($nids))) {
        $storage->delete($nodes);

        $context['message'] = t('Deleting nodes (@nids).', [
          '@nids' => implode(',', $nids)
        ]);

        return count($nodes);
      }

    }
    catch (\Exception $ex) {
      $this->logger->error(
        t("Error deleting node . @error",
          [
            '@error' => $ex->getMessage()
          ])
      );
    }
    return 0;
  }

}
