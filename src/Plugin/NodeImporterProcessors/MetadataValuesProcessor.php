<?php

namespace Drupal\cgspace_importer\Plugin\NodeImporterProcessors;

use Drupal\cgspace_importer\Attribute\NodeImporterProcessor;
use Drupal\Core\StringTranslation\TranslatableMarkup;

use Drupal\cgspace_importer\BaseProcessor;

#[NodeImporterProcessor(
  id: 'cgspace_processor_metadata_values',
  label: new TranslatableMarkup('Metadata values'),
  description: new TranslatableMarkup('Copies all text values from a DSpace metadata field.'),
)]
class MetadataValuesProcessor extends BaseProcessor {

  /**
   * {@inheritdoc}
   */
  public function process(string $source, string $target, array $item): array {
    $entries = $item['metadata'][$source] ?? NULL;
    if (!is_array($entries)) {
      return [];
    }

    $values = [];
    foreach ($entries as $entry) {
      $value = $entry['value'] ?? NULL;
      if (is_string($value)) {
        $values[] = $value;
      }
    }

    // An omitted value preserves the field. Drupal clears explicit empty strings.
    return $values === [] ? [] : [$target => $values];
  }

}
