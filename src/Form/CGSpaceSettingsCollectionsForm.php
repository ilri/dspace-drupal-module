<?php

namespace Drupal\cgspace_importer\Form;

use Drupal\Core\Form\FormStateInterface;

/**
 * Configure example settings for this site.
 */
class CGSpaceSettingsCollectionsForm extends CGSpaceSettingsBaseForm {

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'cgspace_importer_admin_settings_collections';
  }


  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $config = $this->config(static::SETTINGS);
    $config_collections = $this->config(static::COLLECTIONS);

    //if we have communities set get collections
    if(!empty($communities = $config_collections->get()) && !empty($config->get('endpoint'))) {

      $form['collections'] = [
        '#type' => 'fieldset',
        '#title' => $this->t("Select Collections from your Communities"),
        '#tree' => true,
      ];

      $this->addCheckAll($form['collections']);

      foreach ($communities as $community => $collections) {
        $options = [];
        $collections = $this->proxy->getCollections($community);
        foreach ($collections as $collection_uuid => $collection_name) {
          $options[$collection_uuid] = $collection_name;
        }

        if(count($options) > 0) {
          $form['collections'][$community] = [
            '#type' => 'checkboxes',
            '#title' => $this->proxy->getCommunityName($community),
            '#default_value' => $config_collections->get($community),
            '#options' => $options,
            '#check_all' => true,
          ];
        }
      }
    }

    //dpm($config_collections->get());

    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $settings = $this->configFactory->getEditable(static::COLLECTIONS);
    $previous = array_merge(...array_values($settings->get()));
    foreach (array_keys($settings->get()) as $community) {
      $checked = $form_state->getValue(['collections', $community]);
      if ($checked !== NULL) {
        $settings->set($community, array_keys(array_filter($checked)));
      }
    }
    $settings->save();

    $selected = array_merge(...array_values($settings->get()));
    $added = array_diff($selected, $previous);
    foreach ($added as $collection) {
      \Drupal::logger('cgspace_importer')->notice('Collection @collection added', ['@collection' => $collection]);
    }

    $state = \Drupal::state();
    $pending = $state->get('cgspace_importer.collections_added', []);
    $pending = array_merge(array_intersect($pending, $selected), $added);
    $state->set('cgspace_importer.collections_added', array_values(array_unique($pending)));

    parent::submitForm($form, $form_state);
  }

}
