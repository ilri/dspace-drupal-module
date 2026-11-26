# Verifica Drupal 11 e import dell’archivio CGSpace

## Ambiente e percorso eseguito

PHP 8.3, limite PHP 512 MiB, Xdebug spento, MariaDB 10.11 e Country 2.1.3. Il confronto prima/dopo usa Drupal 10.6.22 e Drush 12.5.3. Per la compatibilità è stato usato un sito separato con Drupal 11.4.13 e Drush 13.8.1. [Release Drupal 11.4.13](https://www.drupal.org/project/drupal/releases/11.4.13)

Nel working tree iniziale `create --all` caricava ogni documento con SimpleXML, accumulava gli UUID, costruiva tutte le operazioni con `array_chunk()` e tratteneva i dettagli nel risultato del Batch dopo il salvataggio. In una prova da 100.000 UUID la coda conteneva 2.000 operazioni prima di importare il primo blocco. Nella stessa prova il nuovo comando ha accodato due operazioni. Nelle importazioni per collezione e data la versione iniziale pianificava anche una lettura e un aggiornamento per ciascun risultato.

| Ingresso | Letture e scritture osservate |
| --- | --- |
| `cgspace_importer:create --all` | Indice sitemap, pagine XML e verifica del totale Discover. Un blocco risolve gli UUID già importati, poi richiede i dettagli mancanti e salva i nodi. |
| `cgspace_importer:create` | Una ricerca paginata per ogni collezione selezionata. Le occorrenze in collezioni diverse conservano il loro ordine. La mappatura può aggiornare un nodo esistente. |
| `cgspace_importer:update [YYYY-MM-DD] [--all]` | Discover per data, da mezzanotte UTC quando la data è esplicita. Le collezioni in attesa del primo recupero comprendono lo storico. Il form Sync usa lo stesso servizio e gli stessi callback. |
| `cgspace_importer:delete [--all]` | Verifica tutto l’inventario prima di cancellare. Per lo scope globale confronta i conteggi e conferma su Discover ogni UUID locale assente. Rilegge stato, bundle e identità del candidato prima della cancellazione via Entity API. |

Il client conserva l’interfaccia per ottenere un array dalla sitemap. I comandi usano il generatore con XMLReader e uno spool temporaneo. Il Batch persiste il cursore e i contatori, mentre le righe SQL di lavoro crescono con l’inventario. Per un import filtrato viene pianificata un’operazione di ricerca per collezione selezionata, che può leggere più pagine. Il cron può recuperare gli inventari abbandonati. I moduli che estendono l’importer possono configurare `cgspace_importer.mappings`, implementare `NodeImporterProcessorInterface` in `Plugin/NodeImporterProcessors`, alterare le definizioni con `hook_cgspace_importer_processors_info_alter()` e intervenire con i normali hook su entità e file. Un test Kernel rilegge da database il valore prodotto da un plugin esterno con annotazione.

Il test di cancellazione per collezioni conferma anche una semantica preesistente importante. Eseguendo `cgspace_importer:delete` senza `--all` e con zero collezioni configurate, l’insieme da conservare è vuoto. In questa configurazione il comando cancella le pubblicazioni importate e pubblicate, anche quando il relativo UUID è presente in CGSpace. La riconciliazione globale richiede `--all`. Un errore leggendo una collezione configurata interrompe invece la riconciliazione e conserva tutti i candidati.

## Origine dei dati

Nello staging, il 21 novembre 2026, quattro sitemap e Discover hanno restituito **159.472 UUID distinti**. Il manifest ordinato ha SHA-256 `2508a55efaf5136c1473b697d851c13b39a6f8fca1603a3bf286c19ef6ab8ed8`. Il server autorizzato per sitemap, REST e trasferimenti di file è `dspacetest.ilri.org`. Le collezioni reali provate sono `e7b9d9ce-9f9d-4fd5-82d0-2ea1576c9c10` e `9966d22f-0369-4e1c-83b1-a1725924b87b`, rispettivamente con 4 e 62 pubblicazioni.

L’indice è `/sitemap_index.xml` e gli URL delle pubblicazioni sono sotto `/items/`. Le letture REST usano `/server/api/discover/search/objects` e `/server/api/core/items/{uuid}`. Nei dodici dettagli congelati i link ai contenuti dei bitstream, comprese le miniature, risolvono sullo stesso host HTTPS sotto `/server/api/core/bitstreams/{uuid}/content`. L’acquisizione e il trasporto di benchmark controllano l’origine anche prima di seguire i redirect.

Su un item della prima collezione, Discover e dettaglio contenevano entrambi 24 chiavi di metadati. Solo il dettaglio richiesto con gli embed forniva bundle, collezione proprietaria e collezioni mappate. Il modulo ricava da questi embed i link a PDF e miniatura. Trasferisce il contenuto della miniatura e salva il link al PDF.

Il replay usa UUID reali nell’ordine del manifest e **12 dettagli campione**, con titoli distinguibili, un insieme ripetibile di autori e nomi di file distinti. I dati Drupal e i file vengono scritti effettivamente. Le latenze del replay misurano il servizio HTTP locale. Le misure di staging usano le risposte originali in rete. La suite PHPUnit usa solo SQLite e risposte locali.

Il working tree iniziale ha SHA-256 `4f4c40591a58e2ccb506df9e9533bcbc4c8effb37ee67d935dcf2859c68cb5d9`. Nella directory `.cgspace-benchmark` della radice Composer si trovano le tre patch di revisione, le copie del codice, il manifest congelato e i risultati grezzi. I JSON includono le impronte e l’andamento della memoria. I JSONL contengono tempi e memoria dei singoli processi PHP.

## Staging e upgrade

| Prova diretta su Drupal 11 | Record salvati e distinti | Secondi | Record/s | PHP / RSS gruppo, MiB | HTTP |
| --- | ---: | ---: | ---: | ---: | --- |
| Due collezioni, UUID confrontati con una lettura indipendente | 66 | 94,4 | 0,70 | 22,0 / 197,6 | 2 ricerche, 66 dettagli, 53 file |
| Globale, arresto programmato al primo blocco | 50 | 85,7 | 0,58 | 20 / 195,2 | 5 sitemap, 1 ricerca, 50 dettagli, 30 file |

La prova globale di staging precede il rilascio della cache dei tag. Le due collezioni sono state misurate di nuovo con il codice finale. Nella prova globale almeno una miniatura ha risposto HTTP 401. Il processor ha registrato l’errore e ha importato la pubblicazione accessibile. Nella verifica indipendente delle due collezioni i 66 dettagli hanno richiesto in totale 81,8 s. Per le miniature, anche un errore temporaneo lascia proseguire il checkpoint se le pubblicazioni vengono salvate. Il trasporto ha eseguito le letture in serie.

Due letture di controllo su Discover hanno provato anche il filtro esatto `search.resourceid` usato prima della cancellazione globale. Per un UUID noto dello staging è tornato un solo risultato con lo stesso UUID. Per un UUID verificato assente dal manifest sono tornati zero risultati. I due GET sono fuori dai tempi della tabella.

Il profilo minimal di Drupal 11 ha installato il modulo, il campo body e il form display con i due riferimenti nascosti. L’upgrade ha ripristinato su Drupal 11 una copia MariaDB creata dal Drupal 10 originale, con 1.000 pubblicazioni e i file. Dopo `updatedb` coincidono le impronte di NID, revisioni, campi, termini, file, configurazione dell’importer e checkpoint. Drush 13 ha registrato i tre comandi. Il replay sul sito aggiornato ha conservato i 1.000 nodi alla seconda creazione e ha aggiornato i 10 titoli del sottoinsieme.

Nella prova locale di interruzione un worker reale è stato terminato dopo 50 salvataggi. Il checkpoint era ancora quello iniziale. Il rilancio sul medesimo database ha completato 120 UUID distinti mantenendo tutti i primi 50 NID.

## Replay su Drupal 10

| Versione e scenario | Archivio | Record elaborati | Secondi | Record/s | Picco PHP MiB | Picco RSS gruppo MiB | HTTP | Esito |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | --- |
| Prima · Primo import | 1.000 | 1.000 | 29,24 | 34,19 | 408,1 | 575,6 | 1.836 | OK |
| Dopo · Primo import | 1.000 | 1.000 | 21,31 | 46,92 | 22,0 | 187,5 | 1.837 | OK |
| Prima · Ripetizione | 1.000 | 1.000 | 1,25 | 798,22 | 12,0 | 172,0 | 2 | OK |
| Dopo · Ripetizione | 1.000 | 1.000 | 0,62 | 1.604,87 | 12,0 | 155,1 | 3 | OK |
| Prima · Incrementale | 1.000 | 10 | 1,23 | 8,11 | 22,0 | 183,5 | 22 | OK |
| Dopo · Incrementale | 1.000 | 10 | 1,24 | 8,06 | 18,0 | 180,7 | 21 | OK |
| Prima · Primo import | 10.000 | 1.800 | 134,14 | 13,42 | 330,0 | 686,7 | 3.302 | OOM |
| Dopo · Primo import | 10.000 | 10.000 | 214,60 | 46,60 | 22,0 | 188,3 | 18.337 | OK |
| Prima · Ripetizione | 10.000 | 10.000 | 163,21 | 61,27 | 14,0 | 177,8 | 2 | OK |
| Dopo · Ripetizione | 10.000 | 10.000 | 1,23 | 8.145,57 | 12,0 | 171,9 | 3 | OK |
| Prima · Incrementale | 10.000 | 100 | 14,63 | 6,83 | 56,0 | 201,9 | 202 | OK |
| Dopo · Incrementale | 10.000 | 100 | 2,69 | 37,14 | 26,0 | 190,7 | 201 | OK |
| Prima · Primo import | 100.000 | 1.800 | 117,18 | 15,36 | 330,0 | 691,1 | 3.303 | OOM |
| Dopo · Primo import | 100.000 | 100.000 | 2.587,69 | 38,64 | 22,0 | 188,8 | 183.338 | OK |
| Prima · Ripetizione | 100.000 | 100.000 | 7.670,03 | 13,04 | 32,0 | 221,9 | 3 | OK |
| Dopo · Ripetizione | 100.000 | 100.000 | 14,23 | 7.027,22 | 12,0 | 173,0 | 4 | OK |
| Prima · Incrementale | 100.000 | 1.000 | 257,91 | 3,88 | 396,2 | 566,9 | 2.011 | OK |
| Dopo · Incrementale | 100.000 | 1.000 | 27,50 | 36,36 | 28,0 | 193,9 | 2.010 | OK |

Nel TSV la serie finale usa l’etichetta `bounded`. Per la baseline, `isolated` identifica i tre scenari da 1.000, `paired` la ripetizione da 100.000 e i confronti sul database da 10.000, `bounded` l’incrementale da 100.000 e `1` i primi import interrotti dal limite di memoria. La serie `release` è la misura precedente al rilascio della cache dei tag.

I record elaborati contano i nodi creati al primo import, gli UUID esaminati nella ripetizione e i titoli effettivamente modificati nell’incrementale. A 100.000 record la ripetizione è passata da 7.670,03 a 14,23 secondi (539,0 volte più veloce), con zero scritture. L’incrementale sui 1.000 titoli usa una seconda coppia eseguita dopo la chiusura delle altre prove, con 257,91 s prima e 27,50 s dopo. La versione originale aveva impiegato parte della ripetizione da oltre due ore mentre girava anche la suite. I tempi sono osservazioni sulla macchina locale. La verifica comprende i titoli di tutti i record, l’abbinamento UUID–NID e casi con e senza miniatura.

La baseline ha esaurito i 512 MiB dopo 1.800 creazioni sia a 10.000 sia a 100.000 record richiesti. I 330 MiB della tabella sono l’ultimo picco PHP che un processo ha potuto registrare prima del fatal error. I JSON conservano l’ultimo volume, il messaggio PHP e il picco RSS osservato anche per queste due prove. Le ripetizioni e gli incrementali a 10.000 e 100.000 partono da due ripristini degli stessi snapshot popolati. L’immagine neutra conserva dati e file, gli aggiornamenti di schema avvengono prima del cronometro.

Con soli dieci titoli da aggiornare in un archivio da 1.000, la durata osservata è 1,23 s prima e 1,24 s dopo.

## Archivio completo su Drupal 11

| Sorgente e comando | Nodi distinti | Secondi | Record/s | PHP / RSS gruppo, MiB | Richieste HTTP |
| --- | ---: | ---: | ---: | ---: | ---: |
| Replay, `cgspace_importer:create --all` | 159.472 | 3.691,87 | 43,20 | 22,0 / 194,5 | 292.372 |

Il controllo ha verificato nel database ogni UUID e titolo dei 159.472 record, oltre a 6 casi di collegamento a un file o assenza di miniatura. Questa è la maggiore creazione completata. Per i confronti di velocità prima/dopo si usa esclusivamente Drupal 10.

## Memoria e stato del Batch

| Primo import | RSS al 25% | RSS al 50% | RSS al 75% | RSS al 95% |
| --- | ---: | ---: | ---: | ---: |
| Drupal 10 prima, 1.000 | 227,7 | 269,8 | 315,5 | 355,3 |
| Drupal 10 dopo, 1.000 | 187,1 | 187,4 | 187,3 | 187,5 |
| Drupal 10 dopo, 10.000 | 187,5 | 188,1 | 188,3 | 188,2 |
| Drupal 10 dopo, 100.000 | 188,1 | 188,3 | 188,5 | 188,6 |
| Drupal 11 prima del rilascio dei tag, 159.472 | 198,4 | 201,5 | 204,1 | 207,2 |
| Drupal 11 finale, 159.472 | 194,0 | 194,1 | 194,2 | 194,0 |

La memoria RSS è espressa in MiB ed è la somma dei processi Drush nel campione più vicino al numero di nodi indicato. I picchi riportati sopra provengono dal campionamento a 200 ms. La dimensione del database di lavoro e dello spool temporaneo cresce con gli UUID e con la dimensione dei documenti XML. La memoria PHP è legata alla dimensione del blocco, impostata a 50 nodi, e della pagina Discover, impostata a 100 risultati.

Sul primo replay completo in Drupal 11, il worker passava da 22 a 40 MiB, con picco 43,0 MiB. Su 250 e 1.000 pubblicazioni la cache delle invalidazioni conteneva rispettivamente 341 e 1.091 tag. Drupal memorizza anche il tag delle revisioni di ogni nodo. A transazione chiusa il modulo chiama il metodo pubblico `CacheTagsChecksumInterface::reset()`, che core descrive come utilizzato nei test e che svuota le cache in memoria del servizio. Nella stessa sonda da 1.000 record sono rimasti al massimo 30 tag. Al secondo import completo il picco è 22,0 MiB e coincidono tutte le impronte della prima esecuzione da 159.472 pubblicazioni. Un test verifica due invalidazioni consecutive della stessa pubblicazione e la sopravvivenza di una voce di cache estranea.

Il primo intervento isolato libera il dettaglio appena elaborato. Su 1.000 creazioni ha portato il picco PHP da 406,1 a 34,0 MiB e la durata da 25,62 a 21,88 s. Le due varianti differiscono solo nel rilascio dei payload.

| Diagnostica su 250 creazioni | Prima | Dopo |
| --- | ---: | ---: |
| Risultati serializzati, byte | 8.454.659 | 185 |
| Sandbox serializzato, byte | 6 | 67 |
| Riga Batch persistita, byte | 8.476.950 | 22.872 |
| Coda persistita, byte | 120.165 | 149 |
| SELECT per UUID | 250 | 5 |
| SELECT su tassonomie | 3.983 | 3.983 |
| SELECT su file | 416 | 416 |

I byte persistiti sono i massimi della riga e della coda misurati separatamente dopo un salvataggio del Batch via API Drupal. L’indice non univoco sul campo UUID e la ricerca per blocchi mantengono gli stessi NID. Su un campione di 1.800 nodi, EXPLAIN è passato da una scansione completa all’accesso per intervallo sull’indice `field_cg_uuid_cgspace_uuid`.

## Test, costi residui e limiti

| Drupal e prova | Durata PHPUnit | Test | Asserzioni | Deprecazioni |
| --- | ---: | ---: | ---: | ---: |
| 10.6.22 · 1 | 11:38.338 | 129 | 1704 | 0 |
| 10.6.22 · 2 | 09:48.600 | 129 | 1704 | 0 |
| 11.4.13 · 1 | 09:20.240 | 129 | 1649 | 8 |
| 11.4.13 · 2 | 09:07.441 | 129 | 1649 | 8 |

Le quattro esecuzioni hanno restituito exit code 0, con zero fallimenti e zero test saltati. Su Drupal 11, sette messaggi di deprecazione provengono da Country 2.1.3 e uno dal processor di test che esercita volutamente il vecchio formato di annotazione. Sul working tree iniziale, 117 test e 1.531 asserzioni erano già verdi. Un test Kernel esercita anche il cron otto giorni dopo l’abbandono di un batch di cancellazione e verifica i NID sopravvissuti al tentativo di ripresa del batch scaduto e a un batch attivo.

Sul replay Drupal 10 da 100.000 creazioni, il mapping ha richiesto 1.030,7 s e il salvataggio dei nodi 1.248,5 s sui 2.587,7 s totali. Il mapping include le richieste delle miniature. Le 3.983 SELECT sulle tassonomie per 250 record identificano un margine per riusare i termini all’interno del blocco. In staging, dove i soli dettagli hanno assorbito 81,8 s su 94,4 s, il primo costo da affrontare per ridurre il tempo reale è la latenza dei dettagli. Un prefetch limitato merita una prova separata che conservi ordine di salvataggio, hook e limiti del servizio.

I valori di throughput del replay dipendono dai dodici payload campione e dalla latenza locale. I test coprono interruzione, errori di pagina, incompletezza delle sitemap e delle risposte Discover e aggiornamento al cambio di data. Restano fuori dalle misure un import diretto di tutte le pubblicazioni in rete, import concorrenti sullo stesso sito e una distribuzione dei metadati ricavata da tutti i dettagli originali. [Serie misurate e tempi per tipo di richiesta](MEASUREMENTS.tsv) · [Comandi per riprodurre](README.md)
