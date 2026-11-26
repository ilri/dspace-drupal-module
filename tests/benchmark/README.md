# Benchmark locale di cgspace_importer

Il comando misurato è Drush. Il runner ripristina database e file prima del cronometro, controlla ambiente e database effettivi e campiona tutti i processi del gruppo Drush, compresi i worker. I comandi seguenti presuppongono la radice Composer di `cgspace-importer-dev`. Le due directory di benchmark sono progetti DDEV fratelli, ciascuno con il proprio servizio MariaDB. Il runner può sostituire il contenuto del database di questi due progetti.

## Suite indipendente dalla rete

```sh
ddev exec bash packages/cgspace_importer/tests/run.sh
(cd ../cgspace-importer-bench11 && ddev exec bash packages/cgspace_importer/tests/run.sh)
```

## Preparazione degli ambienti

Il working tree iniziale e il manifest usati per le misure di questa revisione sono conservati in `.cgspace-benchmark` nella radice del progetto. Per replicare il confronto su un altro computer, trasferire `states/` e `dataset/` da quella directory. Per misurare il solo modulo corrente, creare un dataset con il comando di acquisizione indicato sotto. Il progetto Drupal 10 usa il lock Composer del progetto locale. Il progetto Drupal 11 fissa core, core-dev e Drush.

```sh
B=packages/cgspace_importer/tests/benchmark
python3 "$B/prepare.py" 10
python3 "$B/prepare.py" 11
(cd ../cgspace-importer-bench10 && ddev start && ddev composer install --no-interaction)
(cd ../cgspace-importer-bench11 && ddev start && ddev composer install --no-interaction)
```

Per acquisire un nuovo manifest, usare una directory di destinazione vuota. Il comando legge in serie lo staging, controlla l’origine di ciascun URL ed eventuale redirect e confronta il totale distinto delle sitemap con Discover. Nel progetto consegnato il dataset congelato è già disponibile.

```sh
python3 packages/cgspace_importer/tests/benchmark/capture.py .cgspace-benchmark/dataset
```

Su due ambienti di benchmark appena creati, installare i siti e registrare gli snapshot iniziali. Per ricostruire un confronto storico, usare `baseline` sul progetto 10 durante questa inizializzazione. Gli snapshot di questa revisione sono già presenti nei progetti locali.

```sh
B=packages/cgspace_importer/tests/benchmark
python3 "$B/deploy.py" 10 baseline --profile
python3 "$B/deploy.py" 11 working --profile
for major in 10 11; do
  (cd "../cgspace-importer-bench$major" &&
    ddev exec vendor/bin/drush site:install minimal -y &&
    ddev exec vendor/bin/drush en cgspace_importer dblog -y &&
    ddev exec python3 bench-tool/run.py init)
done
```

Il bind mount `/mnt/cgspace-snapshots` punta a `.ddev/db_snapshots/cgspace-importer` del progetto di benchmark. Conserva gli archivi sul disco host anche dopo un riavvio. Il primo import misura la creazione di nodi con database vuoto. Il secondo verifica tutti gli UUID sullo stesso archivio e salta quelli presenti. L’aggiornamento modifica il titolo di una pubblicazione ogni cento a partire dal record 100.

## Ripetere le misure

Usare un’etichetta nuova per conservare ogni esecuzione. Le sonde vengono inserite solo nella copia di benchmark. In un progetto nuovo eseguire il primo import ottimizzato per produrre gli snapshot popolati alle diverse dimensioni.

```sh
B=packages/cgspace_importer/tests/benchmark
python3 "$B/deploy.py" 10 working --profile
(cd ../cgspace-importer-bench10 &&
  ddev exec python3 bench-tool/run.py matrix 1000 --label prova2 &&
  ddev exec python3 bench-tool/run.py matrix 10000 --label prova2 &&
  ddev exec python3 bench-tool/run.py matrix 100000 --label prova2)
python3 "$B/compare.py" --label confronto2
```

`python3 packages/cgspace_importer/tests/benchmark/compare.py --verify-only --label confronto2` confronta di nuovo le impronte delle pubblicazioni, gli abbinamenti UUID–NID e i file campionati a partire dai JSON già raccolti.

Con gli snapshot di questa revisione già presenti, un solo comando ripete la serie finale. Misura l’incrementale originale da 100.000 nodi, poi i tre scenari ottimizzati a 1.000, 10.000 e 100.000 su Drupal 10 e il primo import del manifest intero su Drupal 11. Attende la conclusione di ogni misura prima di avviare la successiva.

```sh
python3 packages/cgspace_importer/tests/benchmark/compare.py --full-replay --label revisione2
```

Per isolare il solo aggiornamento dei 1.000 titoli su un archivio da 100.000, usare il medesimo snapshot popolato per entrambe le varianti. Questa prova richiede lo snapshot `neutral-100000` preparato da `compare.py`.

```sh
B=packages/cgspace_importer/tests/benchmark
for variante in baseline working; do
  python3 "$B/deploy.py" 10 "$variante" --profile &&
    (cd ../cgspace-importer-bench10 &&
      ddev exec python3 bench-tool/run.py update 100000 --initial neutral-100000 --label incrementale2) || break
done
```

`compare.py` prepara una copia popolata con lo schema precedente e la stessa associazione fra UUID e NID. Entrambe le versioni ricevono la stessa immagine, inclusi i file. Gli aggiornamenti di schema della versione in prova precedono il cronometro. Il confronto copre anche il solo rilascio dei dettagli elaborati. Per ripetere il primo import della baseline alle dimensioni a cui ha esaurito la memoria, eseguire i comandi separatamente.

```sh
python3 packages/cgspace_importer/tests/benchmark/deploy.py 10 baseline --profile
(cd ../cgspace-importer-bench10 && ddev exec python3 bench-tool/run.py create 10000 --label limite2)
(cd ../cgspace-importer-bench10 && ddev exec python3 bench-tool/run.py create 100000 --label limite2)
python3 packages/cgspace_importer/tests/benchmark/deploy.py 10 working --profile
```

Per ripetere la misura dei byte persistiti dal Batch, ripristinare la stessa immagine vuota con entrambe le versioni. L'opzione diagnostica conta anche le SELECT su UUID, nodi, termini e file. Le prove di durata della tabella usano le sonde di tempo e memoria con la diagnostica SQL disattivata.

```sh
B=packages/cgspace_importer/tests/benchmark
for variante in baseline working; do
  python3 "$B/deploy.py" 10 "$variante" --profile &&
    (cd ../cgspace-importer-bench10 &&
      ddev exec python3 bench-tool/run.py create 250 --label stato2 --diagnostics) || break
done
```

Per ripetere il primo import del manifest completo su Drupal 11, usare lo stesso replay congelato. Il ripristino dello snapshot vuoto avviene automaticamente prima della misura. Il comando termina dopo il controllo dei titoli e degli UUID nel database.

```sh
python3 packages/cgspace_importer/tests/benchmark/deploy.py 11 working --profile
(cd ../cgspace-importer-bench11 && ddev exec python3 bench-tool/run.py create 159472 --label archivio2)
```

## Upgrade, interruzione e staging

`upgrade.py` usa una copia dell’archivio da 1.000 nodi e dei file Drupal 10. Nell’ambiente consegnato gli input si trovano in `bench-data/upgrade-from10.{sql.gz,files.tgz}` del progetto 11. Per rigenerarli copiare `populated-1000.sql.gz` e `populated-1000.files.tgz` dalla directory snapshot del progetto 10, rinominandoli rispettivamente `upgrade-from10.sql.gz` e `upgrade-from10.files.tgz`.

```sh
python3 packages/cgspace_importer/tests/benchmark/deploy.py 11 working --profile
(cd ../cgspace-importer-bench11 &&
  ddev exec python3 bench-tool/upgrade.py &&
  ddev exec python3 bench-tool/resume.py)
(cd ../cgspace-importer-bench11 && ddev exec python3 bench-tool/run.py stage-collections 66 --label stage2)
(cd ../cgspace-importer-bench11 && ddev exec python3 bench-tool/run.py stage-global 159472 --label stage2)
```

Il percorso globale di staging si arresta intenzionalmente dopo il primo blocco di 50 scritture ed esce con stato 1. `resume.py` esegue una prova distinta e interamente locale. Interrompe il worker, verifica il checkpoint e rilancia il comando sul medesimo database.

## Lettura dei risultati

I file in `bench-data/results/` di ogni progetto includono i riepiloghi JSON, i campioni dei processi in JSONL e l’output Drush. La durata comprende pianificazione, batch e callback finale. Le impronte, le verifiche dei dati e i ripristini sono fuori tempo. Il picco RSS somma i processi del gruppo osservati ogni 200 ms e può includere pagine condivise. Il picco PHP è il massimo registrato per singolo processo. Un processo terminato per esaurimento della memoria può lasciare come ultimo campione un valore inferiore al limite che ha raggiunto.

Il runner campiona database, dimensione della riga Batch e coda ogni due secondi. Una prova diagnostica separata serializza risultati e sandbox al termine dei blocchi, chiede a Drupal di persistere il Batch e misura i byte effettivi della riga e della coda. Conta anche le letture SQL per tabella. Le durate HTTP delle miniature ricadono anche nel tempo di mapping. Le impronte comprendono tutti i campi correnti con i rispettivi delta, termini e riferimenti ai file. Per le revisioni verificano NID, VID, lingua, titolo e stato. Per le miniature controllano anche i byte di un campione. Nel TSV le celle diagnostiche vuote indicano una misura non raccolta. [Misure e riscontri](REPORT.md)

Per esportare le misure raccolte in TSV dalla radice del progetto

```sh
python3 packages/cgspace_importer/tests/benchmark/summarize.py \
  ../cgspace-importer-bench10/bench-data/results ../cgspace-importer-bench11/bench-data/results
```
