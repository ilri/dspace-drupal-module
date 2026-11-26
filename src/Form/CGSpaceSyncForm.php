<?php

namespace Drupal\cgspace_importer\Form;


use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Datetime\DrupalDateTime;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\cgspace_importer\ImportBatch;
use Symfony\Component\DependencyInjection\ContainerInterface;

class CGSpaceSyncForm extends FormBase {

  protected ImportBatch $command;

  /**
   * {@inheritDoc}
   */
  public function __construct(ImportBatch $command) {
    $this->command = $command;
  }

  /**
   * {@inheritDoc}
   */
  public static function create(ContainerInterface $container) {
    return new static($container->get(ImportBatch::class));
  }
  /**
   * {@inheritDoc}
   */
  public function getFormId()
  {
    return 'cgspace_importer_sync_form';
  }
  /**
   * {@inheritDoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state)
  {

    $last_run = \Drupal::state()->get('cgspace_importer.last_run');
    $collections = $this->command->configuredCollectionIds();

    // Drush can change the last successful run between visits to this form.
    $form['#cache']['max-age'] = 0;
    $form['last_run'] = [
      '#type' => 'datetime',
      '#title' => $this->t('Since'),
      '#required' => TRUE,
      '#date_time_element' => 'none',
      '#date_timezone' => 'UTC',
      '#default_value' => $last_run ? new DrupalDateTime($last_run, 'UTC') : NULL,
    ];
    if (!$last_run && $collections !== []) {
      $form['last_run']['#description'] = $this->firstImportInstructions($collections === NULL);
    }

    $form['scope'] = [
      '#type' => 'item',
      '#title' => $this->t('Update scope'),
      '#markup' => match ($collections) {
        NULL => $this->t('All CGSpace publications'),
        [] => $this->collectionSelectionInstructions(),
        default => $this->formatPlural(count($collections), '1 selected collection', '@count selected collections'),
      },
    ];
    if ($collections && $last_run) {
      $form['scope']['#description'] = $this->t('Newly selected collections awaiting import include their full history.');
    }

    $form['actions']['#type'] = 'actions';
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Sync'),
      '#button_type' => 'primary',
      '#disabled' => !$last_run || $collections === [],
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    $collections = $this->command->configuredCollectionIds();
    if ($collections === []) {
      $form_state->setError($form['scope'], $this->collectionSelectionInstructions());
    }
    elseif (!\Drupal::state()->get('cgspace_importer.last_run')) {
      $form_state->setError($form['last_run'], $this->firstImportInstructions($collections === NULL));
    }
    $form_state->set('update_all_collections', $collections === NULL);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $date = $form_state->getValue('last_run');
    $this->command->update($date->format('Y-m-d'), ['all' => $form_state->get('update_all_collections') === TRUE]);
    $form_state->setRedirect('cgspace_importer.sync');
  }

  /**
   * Explains how to initialize synchronization before using the web form.
   */
  private function firstImportInstructions(bool $all): TranslatableMarkup {
    return $this->t('A start date is required for updates. Run <code>@command</code> for the first import, then return to this page.', [
      '@command' => $all ? 'drush cgspace_importer:create --all' : 'drush cgspace_importer:create',
    ]);
  }

  private function collectionSelectionInstructions(): TranslatableMarkup {
    return $this->t('Select at least one collection in the Collections settings before synchronizing.');
  }

}
