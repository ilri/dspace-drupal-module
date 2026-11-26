# Suite di regressione di cgspace_importer

Dalla radice Composer del progetto DDEV, con le dipendenze di sviluppo installate, eseguire

```sh
ddev exec bash packages/cgspace_importer/tests/run.sh
```

Per riprodurre il caso di cancellazione con due pubblicazioni e un elenco remoto incompleto

```sh
ddev exec bash packages/cgspace_importer/tests/run.sh --filter testIncompleteRemoteListPreservesLocalNodes
```

Il runner inoltra le opzioni a PHPUnit. Per esempio, `--filter testCreateUpdateAndReplayPreserveNid` ripete la prova iniziale. I test sui possibili difetti usano asserzioni ordinarie. Il codice di uscita e il riepilogo includono anche quei casi. Gli esiti osservati, con i nomi dei test per riprodurli, sono raccolti nel [resoconto delle due esecuzioni](BASELINE.md).

## Nuova installazione

La suite usa PHP 8.3. Su Drupal 10.6.22 gira con Drush 12.5.3 e PHPUnit 9.6. Su Drupal 11.4.13 usa Drush 13.8.1 e PHPUnit 11.5 tramite `drupal/core-dev`. Usa il progetto Composer con Drupal core, il suo scaffold, il modulo e la sua dipendenza `drupal/country`. Nel progetto locale i pacchetti di sviluppo sono in `composer.lock`. Per preparare un altro progetto con le stesse versioni Drupal e Drush, dalla sua radice Composer aggiungere le dipendenze mancanti con

```sh
ddev composer require --dev --minimal-changes --no-scripts \
  'phpunit/phpunit:^9.6.34' 'phpspec/prophecy-phpunit:^2' 'mikey179/vfsstream:^1.6.11' \
  'symfony/phpunit-bridge:^6.4' 'behat/mink:^1.11' 'behat/mink-browserkit-driver:^2.2' \
  'symfony/browser-kit:^6.4' 'symfony/css-selector:^6.4' 'symfony/dom-crawler:^6.4.40'
```

Il comando di avvio usa il percorso del modulo in questo progetto. Se Composer lo installa in un'altra directory, usare il percorso corrispondente di `tests/run.sh`. Il container fornisce Bash, rsync, PDO SQLite, XML e i programmi GNU usati dal runner. È sufficiente avere il codice Drupal e il suo scaffold per avviare i test anche prima dell'installazione del sito.

## Isolamento

Ogni invocazione prepara una directory privata distinta sotto `/tmp` nel container. La copia contiene core, vendor, i template di installazione, country e il working tree del modulo. Il symlink del modulo punta alla copia. Drupal crea i siti PHPUnit con SQLite e prefissi separati. Il runner avvia due server PHP su porte assegnate dal sistema e vincolate a `127.0.0.1`, uno per Drupal e uno per DSpace. All'uscita chiude i server e rimuove la directory.

Prima dei comandi applicativi, il test verifica con Drush il document root, il sito, il driver, il file SQLite e il prefisso effettivi. Anche i processi batch risolvono lo stesso sito attraverso il suo URI. Le risposte DSpace sono associate al singolo test. Nei casi di guasto, il server registra quale risposta di errore ha effettivamente servito. I due JSON di partenza sono copie delle risposte manuali originarie in `web/cgspace-test`. La suite porta con sé queste copie, i dati embedded e una miniatura PNG.

## Comportamenti verificati

| Livello | Verifiche |
| --- | --- |
| Unit | Valori presenti, assenti e vuoti, Unicode, DOI, link, Paesi e date parziali. Il client interpreta bitstream, comunità, collezioni e sitemap. Il trasporto Guzzle simulato verifica anche l'identificativo dell'importer e risposte illeggibili. |
| Kernel | Persistenza dei 25 mapping distribuiti e degli undici processor, ordine e ripetizioni degli autori, campi multivalore, formati di testo, vocabolari, riuso dei termini, file e percorsi con token. Copre il cambio di bundle e campo identificativo, le ricerche del client, i contatori dei batch insieme ai nodi salvati, lo schema di configurazione e gli update hook 800102 e 800103 su configurazioni precedenti ricostruite. |
| Drush e batch | Comandi completi e alias di creazione, aggiornamento e cancellazione. Copre collezioni sovrapposte, pagine multiple, sitemap e ricerca globale, checkpoint, recupero di nuove collezioni, replay identico, elementi incompleti, elenchi vuoti ed errori di trasporto e decodifica. Le verifiche rileggono i NID dal database. |
| Form Drupal | Installazione su profilo minimal, form display e campi nascosti, permessi, persistenza delle impostazioni, gerarchia delle comunità, scelta delle collezioni e dei vocabolari e disinstallazione. Per Sync il browser verifica prima importazione via Drush, aggiornamenti globali o per collezione, blocco della selezione incompleta, recupero dello storico e invii di un form aperto prima di una modifica alla selezione. |

Drupal verifica lo schema delle configurazioni del modulo durante installazione e salvataggio nei test. Il test `testConfigSchemaCoversMappingsAndSavedFormSettings` controlla anche i sette oggetti con i valori distribuiti o prodotti dai form.

La suite verifica anche il recupero di una modifica pubblicata durante un import, l’avanzamento del checkpoint dopo un update parziale, il recupero manuale dalla data precedente, il report in Drush e nei log e la conservazione del checkpoint quando tutta la sorgente è irraggiungibile e il salvataggio della pubblicazione quando la miniatura restituisce HTTP 401 o 503. Simulando otto giorni fra due inventari, controlla che dopo il cron un vecchio batch di cancellazione conservi tutti i nodi e che quello attivo possa ancora riconciliarli. Un altro test registra un processor personalizzato con l'annotazione usata dai moduli esistenti e controlla il valore salvato.

BrowserKit copre le richieste e gli invii dei form, compreso il percorso del batch senza JavaScript. Restano fuori copertura i clic JavaScript su *Check all* e *Uncheck all*, i dettagli di presentazione e le importazioni concorrenti. Le prove di volume, l’upgrade della copia MariaDB popolata e le letture sullo staging si eseguono separatamente. [Benchmark e riproduzione](benchmark/README.md)
