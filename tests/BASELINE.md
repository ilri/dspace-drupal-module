# Risultati sul working tree prima del refactoring

Working tree del branch `refactor/cgspace-importer`, basato su `084547c`, incluse le modifiche locali al batch, all'importer e al form display. Ambiente DDEV con Drupal 10.6.22, PHP 8.3.36, Drush 12.5.3 e PHPUnit 9.6.39. Le attese dei test falliti rendono espliciti i comportamenti su cui decidere. I nomi dei metodi nelle tabelle funzionano come argomento di `--filter`.

| Esecuzione | Test | Asserzioni | Superati | Fallimenti | Errori | Saltati | Tempo PHPUnit | Codice di uscita |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Prima | 84 | 933 | 57 | 24 | 3 | 0 | 6 min 57 s | 1 |
| Seconda | 84 | 933 | 57 | 24 | 3 | 0 | 6 min 03 s | 1 |

Le due esecuzioni consecutive hanno usato directory e database SQLite distinti. Coincidono gli esiti di tutti i 31 casi Unit, 23 Kernel e 30 funzionali, inclusi i singoli dataset in errore. In entrambe Symfony PHPUnit Bridge segnala anche una deprecazione diretta del client HTTP.

## Riproduzione della cancellazione

Il test crea due pubblicazioni Drupal con UUID esterni A e B e memorizza i NID assegnati. Entrambe le pubblicazioni figurano anche nella fixture remota. La prima pagina contiene A, la seconda B. La dimensione del blocco di cancellazione consente di elaborare entrambe nella stessa operazione. Si guasta una sola risposta. Il controllo finale confronta tutti i NID rimasti nel database con i NID iniziali.

| Comando | Risposta simulata | Nodi sopravvissuti |
| --- | --- | --- |
| `cgspace-delete --all` | Prima sitemap valida, seconda HTTP 503 | A. B viene cancellata |
| `cgspace-delete --all` | Prima sitemap valida, seconda XML malformato | A. B viene cancellata |
| `cgspace-delete --all` | Indice delle sitemap HTTP 503 | Nessuno |
| `cgspace-delete` | Conteggio della collezione HTTP 503 oppure JSON malformato | Nessuno |
| `cgspace-delete` | Conteggio valido, seconda pagina della ricerca HTTP 503 | A e B |

Per riprodurre dalla radice del progetto il solo caso della seconda sitemap con HTTP 503

```sh
ddev exec --raw -- bash packages/cgspace_importer/tests/run.sh \
  --filter 'testIncompleteRemoteListPreservesLocalNodes@second sitemap unavailable'
```

Nel test mirato, prima del batch i NID erano `[1, 2]`. Dopo il batch il database conteneva soltanto il NID `1`. Il filtro `testIncompleteRemoteListPreservesLocalNodes` esegue tutti e sei i dataset.

Il controllo complementare `testMixedChunkAndProtectedNodes` usa un elenco remoto completo contenente soltanto A. Con entrambi i comandi sopravvivono A, la bozza e il nodo di altro tipo. Viene rimossa la sola pubblicazione B. La seconda esecuzione sullo stesso stato conserva gli stessi NID. Il modulo documenta separatamente la rimozione degli import pubblicati quando si avvia `cgspace-delete` con la selezione delle collezioni vuota. Anche questo caso ha un test dedicato.

## Altre asserzioni fallite

| Metodo o dataset | Risultato osservato |
| --- | --- |
| `testExplicitDateIncludesTheMorning` | Con data `2024-06-15` viene importato l'item delle 15:30 UTC. Quello delle 00:00:01 dello stesso giorno viene escluso. |
| `testFailedSearchPreservesCheckpoint` | Con un HTTP 503 sulla ricerca il batch avanza `last_run`, pur avendo scritto zero pubblicazioni. |
| `testFailedNewCollectionCanBeRetried` | Il primo conteggio di una collezione appena aggiunta fallisce. Al secondo tentativo, con il servizio ripristinato, l'item più vecchio del checkpoint rimane assente. |
| `testDeleteCountReflectsTwoRemovedNodes` | Due nodi vengono effettivamente rimossi nello stesso blocco. Il totale `deleted` vale 1. |
| `testFailedWriteIsNotReportedAsSuccessful`, creazione e aggiornamento | Un mapping con plugin inesistente impedisce la scrittura. Il batch riporta comunque `created = 1` oppure `updated = 1`. Nel secondo caso il NID e il titolo precedenti restano nel database. |
| `testDuplicateSitemapItemCount` | La sitemap contiene un UUID già importato e uno nuovo. Il primo conserva NID e titolo, il secondo viene creato, ma il totale `skipped` vale 0. |
| `testMissingDetailUuidCannotCreateAnUnidentifiableNode` | La ricerca fornisce un UUID e il dettaglio ha un nome valido ma omette l'UUID. Viene salvato un nodo con `field_cg_uuid` vuoto. |
| `testMultipleAuthorsSurviveImport` | Dei due autori ricevuti, soltanto il primo viene salvato nel campo multivalore. |
| `testConfiguredTextFormat` | Con il formato `filtered_html` installato e richiesto dal mapping, il body viene salvato come `plain_text`. |
| `testOriginalBitstreamDownloadLink` | Il client estrae il PDF originale con nome e URI. Il campo `field_cg_download_link` sul nodo rimane vuoto. |
| `testExistingTermsOnlyMapping` | Con `create: false` il processor crea e collega anche un termine nuovo. |
| `testThumbnailUsesConfiguredDirectoryWithTokens` | La miniatura corta viene salvata nella directory risolta `cgspace/Fixture/covers`. Un nome lungo viene accorciato e finisce nella directory superiore `cgspace/Fixture`. |
| `testAdministrationLandingPermission`, `testSyncOnlyPermission` | Il permesso `administer cgspace` dà accesso ai form specifici ma la pagina principale restituisce 403. Con il solo permesso `sync content from CGSpace` anche la pagina di sincronizzazione restituisce 403. |
| `testHierarchyAndNewCollectionSelection` | Il form salva correttamente la sola collezione spuntata. Nell'elenco di quelle appena aggiunte registra anche la seconda, lasciata deselezionata. |
| `testSyncRemembersFullImportSelection` | Con lo stato `full_imported` attivo il form di sincronizzazione mostra la casella di import globale deselezionata. |
| `testUninstallRemovesSettingsAndSyncState` | La disinstallazione elimina configurazione e `last_run`. Nello state restano `cgspace_importer.collections_added` e `cgspace_importer.full_imported`. |
| `testConfigSchemaCoversMappingsAndSavedFormSettings` | Lo schema non descrive `uuid_field` e `mappings`. Mancano gli schemi dei sei oggetti per impostazioni generali, comunità, collezioni e tre processor. |

## Errori PHP e deprecazione

| Caso | Diagnostica |
| --- | --- |
| `ProcessorTest`, dataset `empty metadata list` | `BaseProcessor.php` legge l'indice 0 di una lista vuota. PHPUnit intercetta `Undefined array key 0`. |
| `ProcessorTest`, dataset `optional link title omitted` | In `LinkProcessor.php`, se il mapping prevede un titolo facoltativo e il metadato manca, viene letta la variabile `$title` non inizializzata. |
| `testFirstSyncAcceptsOrValidatesABlankDate` | Sul sito privo di checkpoint, l'invio del form con data vuota porta a una risposta di errore della fixture di ricerca. Drupal intercetta la deprecazione di `json_decode(null)` nel client. |
| `testUnreadableItemHasNoImportableIdentity`, dataset HTTP 503 | Il dettaglio inutilizzabile viene scartato. Symfony PHPUnit Bridge segnala inoltre una deprecazione diretta per `json_decode(null)`. |

## Controlli superati di riferimento

- Creazione dalla fixture iniziale, aggiornamento del titolo e ripetizione identica producono sempre un solo nodo per UUID e conservano il NID.
- L'assenza di `dcterms.publisher` in un aggiornamento conserva il valore salvato. Un valore presente con stringa vuota svuota il campo.
- L'installazione pulita mantiene nascosti `field_cg_collections_ref` e `field_cg_communities_ref` nel form effettivamente servito. L'update hook 800102 conserva i dati e i mapping precedenti.
- Cambiando bundle e campo identificativo nel mapping, la ricerca e la cancellazione rispettano il nuovo ambito. L'aggiornamento conserva lo stato di bozza e il nodo di altro tipo con lo stesso identificativo sopravvive.
- Collezioni sovrapposte, paginazione, ricerca globale, sitemap con più pagine, deduplicazione dei riferimenti, riuso dei termini e sincronizzazione dal browser con data valida sono verificati sui dati salvati. Un errore nel download di una nuova miniatura conserva il file precedente.

## Verifica dopo le correzioni

Sul medesimo branch sono state eseguite due suite complete consecutive con il comando documentato nel README. Ogni esecuzione crea il proprio database SQLite e usa le risposte DSpace locali anche nei sottoprocessi Drush.

| Esecuzione | Test | Asserzioni | Superati | Fallimenti | Errori | Saltati | Tempo PHPUnit | Codice di uscita |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Prima | 95 | 1091 | 91 | 3 | 1 | 0 | 09:48.907 | 2 |
| Seconda | 95 | 1091 | 91 | 3 | 1 | 0 | 08:00.371 | 2 |

Il confronto ha dato lo stesso esito per tutti i casi e i dataset. Ora passano 23 dei 27 casi segnalati nella baseline precedente e tutti gli 11 casi aggiunti. La deprecazione di decodifica JSON segnalata nella prima baseline è stata eliminata.

### Cancellazione e ripresa

- Con due pubblicazioni presenti e la seconda sitemap in HTTP 503, entrambi i NID ora sopravvivono. Con due collezioni selezionate, un errore nella seconda conserva anche una terza pubblicazione assente dalle risposte valide. Una ricerca incompleta, duplicata o con totali contraddittori conserva i nodi locali.
- Con un inventario completo, un blocco contenente un UUID presente e uno rimosso elimina soltanto il secondo. La bozza e il nodo di altro tipo con lo stesso UUID sopravvivono. Un inventario valido vuoto e una selezione di collezioni vuota mantengono il comportamento documentato.
- Una ricerca fallita, una pagina ripetuta, un dettaglio illeggibile e un errore di scrittura conservano l’istante dell’ultima sincronizzazione riuscita. Dopo il ripristino del dettaglio, il batch aggiorna il titolo sullo stesso NID. Il recupero di una nuova collezione rimuove dalla coda soltanto la collezione elaborata.
- Drupal verifica lo schema durante il salvataggio nei test Kernel e funzionali. Il form conserva le collezioni ancora da importare anche su invii successivi. L’installazione pulita verifica entrambi i campi nascosti del form display.

### Casi aperti dopo la prima serie di correzioni

| Test | Esito osservato | Decisione |
| --- | --- | --- |
| `testMissingDetailUuidCannotCreateAnUnidentifiableNode` | Viene creato un nodo con il campo UUID vuoto quando soltanto la ricerca fornisce l’identificativo. | Usare l’UUID della ricerca oppure scartare il dettaglio. |
| `testMultipleAuthorsSurviveImport` | Dei due autori ricevuti viene salvato il primo. | Stabilire come mappare gli autori multipli. |
| `testFirstSyncAcceptsOrValidatesABlankDate` | Il primo invio con data vuota torna al form con HTTP 200, senza importazioni né avviso di validazione. Mink segnala l’assenza dell’elemento di avviso. | Scegliere la data iniziale oppure richiederla nel form. |
| `testSyncRemembersFullImportSelection` | Con lo stato globale attivo la casella di importazione completa appare deselezionata. | Stabilire quando lo stato deve preselezionare la casella. |

I quattro esiti della tabella si riferiscono alla suite da 95 test. Per eseguire un singolo metodo si può usare `--filter NomeDelTest`. La copertura di JavaScript, concorrenza e volumi reali è descritta nel README.

## Verifica del dettaglio senza UUID

Un UUID presente nell’elenco CGSpace identifica la richiesta di dettaglio. Se alla pubblicazione ricevuta manca la proprietà `uuid` o il suo valore è nullo, vuoto o composto da soli spazi, il batch scarta l’item. Nei cinque casi Kernel il database contiene zero nodi, il contatore `skipped` vale 1 e `last_run` avanza anche con un solo item. La prova comprende uno spazio non separabile Unicode.

Nei batch misti da ricerca e sitemap viene creata la pubblicazione valida. Il nodo già presente conserva NID, UUID, titolo ed editore. Quando lo stesso item incompleto ricompare in una seconda collezione o pagina, i test verificano un solo scarto e un solo errore per quell’UUID nel canale Drupal `cgspace_importer`. Le chiamate dirette ad `add()` e `update()` rispettano la stessa regola. Un errore di lettura HTTP o JSON continua a trattenere il checkpoint.

| Esecuzione DDEV | Test | Asserzioni | Superati | Fallimenti | Errori | Saltati | Tempo PHPUnit | Codice di uscita |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Prima | 104 | 1269 | 101 | 2 | 1 | 0 | 07:57.080 | 2 |
| Seconda | 104 | 1269 | 101 | 2 | 1 | 0 | 07:58.113 | 2 |

Le due esecuzioni complete hanno usato database SQLite distinti e fixture HTTP locali. Restano due fallimenti, `testMultipleAuthorsSurviveImport` e `testSyncRemembersFullImportSelection`, e un errore in `testFirstSyncAcceptsOrValidatesABlankDate`. Riguardano rispettivamente il salvataggio del solo primo autore, la casella di import globale deselezionata e l’assenza di un avviso alla prima sincronizzazione senza data.

Per riprodurre soltanto i casi della correzione dalla radice del progetto DDEV

```sh
ddev exec --raw -- bash packages/cgspace_importer/tests/run.sh --filter 'MissingDetailUuid|DirectWritesRequireADetailUuid'
```

## Verifica degli autori multipli

Prima della correzione, con due voci in `dc.contributor.author`, il test `testMultipleAuthorsSurviveImport` rileggeva dal nodo soltanto la prima. Il campo `field_cg_authors` è di tipo `string`, accetta un numero illimitato di valori e consente fino a 255 caratteri per voce.

I test Kernel verificano ordine, nomi ripetuti, virgole e caratteri Unicode. Un aggiornamento sostituisce l’elenco sullo stesso NID. Una chiave assente, una lista vuota o righe prive di valore conservano gli autori esistenti. Una stringa esplicitamente vuota come unico valore svuota il campo. La prova Drush rilegge gli autori dopo creazione, aggiornamento e ripetizione identica.

L’update hook 800103 è verificato con il processor predefinito sia implicito sia esplicito. Una seconda esecuzione conserva la configurazione già aggiornata. Il test copre anche sorgente, destinazione e processor personalizzati e configurazione rimossa.

| Esecuzione DDEV | Test | Asserzioni | Superati | Fallimenti | Errori | Saltati | Tempo PHPUnit | Codice di uscita |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Prima | 111 | 1357 | 109 | 1 | 1 | 0 | 08:27.472 | 2 |
| Seconda | 111 | 1357 | 109 | 1 | 1 | 0 | 07:59.157 | 2 |

I nove casi mirati sugli autori superano tutte le 133 asserzioni. Nelle due suite complete, eseguite su SQLite distinti con fixture HTTP locali, restano aperti due casi del form di sincronizzazione.

- `testSyncRemembersFullImportSelection` fallisce perché la casella di importazione globale appare deselezionata anche quando `full_imported` è attivo.
- `testFirstSyncAcceptsOrValidatesABlankDate` termina con un errore Mink. Al primo invio senza data, il form torna con HTTP 200, il database contiene zero pubblicazioni e la pagina è priva dell’avviso atteso.

Per ripetere i nove casi mirati dalla radice del progetto DDEV

```sh
ddev exec --raw -- bash packages/cgspace_importer/tests/run.sh --filter '/author|CreateUpdateAndReplayPreserveNid/i'
```

## Verifica della prima sincronizzazione da Drush

`testFirstSyncRequiresDrush` sostituisce `testFirstSyncAcceptsOrValidatesABlankDate`. Su un sito privo di `cgspace_importer.last_run` verifica che il form mostri `drush cgspace_importer:create` e tenga disabilitato **Sync**. Quattro invii diretti combinano data vuota o valida e importazione globale attiva o disattiva. In ogni caso la fixture riceve zero richieste, il database contiene zero pubblicazioni e la coda conserva la collezione da importare.

Dopo un `create` riuscito, il form propone il giorno UTC dell’ultima esecuzione. Cancellare la data produce un errore di validazione e conserva il nodo e la data registrata. Accettando la data proposta, il nodo modificato a mezzanotte UTC viene aggiornato sullo stesso NID. Una pubblicazione modificata un secondo prima resta esclusa.

Il test di ripresa simula un HTTP 503 sul secondo dettaglio dopo il salvataggio del primo nodo. La coda rimane disponibile e il form resta bloccato. Il tentativo successivo conserva il NID già assegnato e importa la seconda pubblicazione. Anche una collezione verificata vuota viene rimossa dalla coda dopo `create`. Le altre collezioni in attesa e quelle interessate solo dall’importazione via sitemap conservano la richiesta di recupero.

| Esecuzione DDEV | Test | Asserzioni | Superati | Fallimenti | Errori | Saltati | Tempo PHPUnit | Codice di uscita |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Prima | 114 | 1457 | 113 | 1 | 0 | 0 | 09:28.777 | 1 |
| Seconda | 114 | 1457 | 113 | 1 | 0 | 0 | 07:24.985 | 1 |

Le due esecuzioni finali hanno usato database SQLite distinti e fixture HTTP locali. L’unico fallimento è `testSyncRemembersFullImportSelection`. Su un sito già sincronizzato con `cgspace_importer.full_imported` attivo, il form presenta la casella di importazione globale deselezionata.

I sei test mirati passano con 147 asserzioni. Per ripeterli dalla radice del progetto DDEV

```sh
ddev exec --raw -- bash packages/cgspace_importer/tests/run.sh --filter 'FirstSync|DrushCreate|EmptyPendingCollection|SitemapCreateAndGlobalSearchUpdate|BrowserSyncImportsOutsideSelection'
```

## Ambito degli aggiornamenti dal form Sync CGSpace

La prova sulla vecchia casella globale è stata sostituita da test che inviano il form e rileggono i nodi salvati. Gli 11 test mirati sono passati con 253 asserzioni.

| Scenario | Esito osservato |
| --- | --- |
| Nessuna comunità selezionata, con nomi di comunità già memorizzati | La ricerca globale importa da due collezioni. Include la pubblicazione modificata a mezzanotte UTC ed esclude quella modificata un secondo prima. |
| Selezione ristretta dopo l’apertura del form | Anche inviando il vecchio parametro `all=1` con `full_imported` attivo, Sync aggiorna il titolo sullo stesso NID e crea solo la nuova pubblicazione compresa nella selezione e nella data. |
| Comunità selezionate con tutte le liste di collezioni vuote | Sia l’invio di un form aperto in precedenza sia l’invio diretto del form disabilitato mostrano l’indicazione per completare **Collections**. Zero richieste alla fixture, zero nodi, data e coda conservate. |
| Collezione aggiunta dopo la prima importazione | Un HTTP 503 sul dettaglio storico conserva la coda e la data. Al tentativo successivo il nodo storico viene creato, la collezione già sincronizzata segue **Since** e dalla coda esce solo la collezione recuperata. |
| Prima importazione e comandi Drush | Il form indica `create` per la selezione e `create --all` per tutto CGSpace. L’aggiornamento Drush con selezione vuota importa la pubblicazione della fixture solo con `--all`. |

Le due esecuzioni consecutive della suite completa hanno usato lo stesso codice, database SQLite distinti e fixture HTTP locali.

| Esecuzione DDEV | Test superati | Asserzioni | Fallimenti | Errori | Saltati | Tempo PHPUnit | Codice di uscita |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Prima | 117 | 1531 | 0 | 0 | 0 | 08:11.525 | 0 |
| Seconda | 117 | 1531 | 0 | 0 | 0 | 07:36.418 | 0 |

Per ripetere la suite dalla radice del progetto DDEV

```sh
ddev exec bash packages/cgspace_importer/tests/run.sh
```
