# [Motore di ricerca interno](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/search.md)

Per la [ricerca interna sul sito](https://turbolab.it/cerca) utilizziamo [Meilisearch](https://www.meilisearch.com/docs/home).

Il pacchetto va installato manualmente, con [webstackup (meilisearch/install.sh)](https://github.com/TurboLabIt/webstackup/blob/master/script/meilisearch/install.sh).

Per l'integrazione in Symfony abbiamo installato:

- [meilisearch/meilisearch-symfony](https://github.com/meilisearch/meilisearch-symfony/wiki/installation)
- [symfony/serializer-pack](https://symfony.com/doc/current/serializer.html)

L'indicizzazione si avvia con [reindex.sh](https://github.com/TurboLabIt/TurboLab.it/blob/main/scripts/reindex.sh), eseguito in notturna via [cron](https://github.com/TurboLabIt/TurboLab.it/blob/main/config/custom/cron). Durante il giorno, l'integrazione con Symfony aggiorna automaticamente l'indice al salvataggio delle entity [configurate](https://github.com/TurboLabIt/TurboLab.it/tree/main/config/packages/meilisearch.yaml) - al momento, è configurata solo l'indicizzazione dell'entity [Article](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Entity/Cms/Article.php).

Se ne occupa [MeilisearchIndexerSubscriber](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/EventListener/MeilisearchIndexerSubscriber.php), non il listener del bundle (spento con `doctrineSubscribedEvents: []`): se Meilisearch non risponde, l'errore finisce nel log e il salvataggio riesce comunque. Un articolo che non deve più essere cercabile (`Article::isIndexable()`: per esempio quando viene bloccato) esce dall'indice al salvataggio stesso, senza aspettare la notte.

È necessario indicizzare plain-text, senza tag HTML. Per farlo, le procedure di indicizzazione invocano automaticamente
[Serializer/ArticleSearchNormalizer.php](https://github.com/TurboLabIt/TurboLab.it/tree/main/src/Serializer/ArticleSearchNormalizer.php).


## Il termine viaggia nel path

Il termine cercato sta nel path della URL (`/cerca/Windowsupdate.log`, `/cerca/ajax/serp/.NET`), quindi può sembrare un file. Le `location` regex di webstackup ([70_security.conf](https://github.com/TurboLabIt/webstackup/blob/master/config/nginx/70_security.conf) e [07_symfony_location.conf](https://github.com/TurboLabIt/webstackup/blob/master/config/nginx/07_symfony_location.conf)) negano `.log`, `.mmdb`, `.php` e i dotfile, e vincono su `location /`: Symfony non vedeva nemmeno la richiesta e l'utente riceveva il 404 di nginx ([🪲 #140](https://github.com/TurboLabIt/TurboLab.it/issues/140)).

Per questo [nginx.conf](https://github.com/TurboLabIt/TurboLab.it/blob/main/config/custom/nginx.conf) dichiara `location ^~ /cerca/`: il `^~` salta le regex per la SERP e per tutti gli endpoint `/cerca/ajax/*`. Un'eventuale nuova route con testo libero nel path deve stare sotto `/cerca/` o avere la sua `location ^~`.

Il kernel di test non passa da nginx: `SearchTest::testFileLookingTermReachesSymfony` verifica questi termini via HTTP reale.

I redirect che portano il termine nel path (quello da `/cerca?query=…`, che usa anche il form di `/scrivi`, e il fallback non-AJAX di `/cerca/ajax/serp/`) lo mettono in un solo segmento codificato con `rawurlencode()`, come fa `search.js` con `encodeURIComponent()`: [SearchController::generateSearchUrl()](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Controller/SearchController.php). Passando dai parametri del router, un `/` nel termine resterebbe un separatore.

⚠️ Un termine con un segmento `.` o `..` (`./configure`, `cd ../..`) nel path non ci può stare. Il browser risolve il segmento, anche scritto `%2E`: la ricerca perdeva il termine, o finiva sulla homepage. E il router di Symfony lo rifiuta: da 8.1.12 quando genera la URL (`Parameter "termToSearch" for route "app_search" must not add "." or ".." segments to the path`: un'eccezione in dev e test, un 500 in produzione), da 8.2.1 anche quando la riceve, pure con lo slash codificato come lo manda `search.js` (`No routes found for "/cerca/.%2Fconfigure"`: un 404).

Un termine così viaggia quindi nella query string. [SearchDotSegmentListener](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/EventListener/SearchDotSegmentListener.php), prima del router, lo sposta lì quando arriva nel path: `/cerca/ajax/serp/.%2Fconfigure?format=1` ➡ `/cerca/ajax/serp?query=.%2Fconfigure&format=1`. Vale per chiunque lo mandi: la pagina di ricerca, il forum, i selettori di link dell'editor, la barra di ricerca del browser ([open-search.xml](https://github.com/TurboLabIt/TurboLab.it/blob/main/public/misc/open-search.xml)), un vecchio link. La pagina e gli endpoint leggono il termine da `query`, e solo per questi termini `/cerca?query=…` risponde senza fare il redirect. Se i `..` risalgono oltre la radice (`/cerca/..%2F..%2Fetc`) la richiesta non arriva a Symfony: è un 400 di nginx. Test: [DotSegmentRedirectTest](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Smoke/DotSegmentRedirectTest.php).


## Aggiornamento

L'aggiornamento di Meilisearch avviene tramite apt, insieme al resto.

Il formato dei dati è però legato alla versione dell'engine: avviando la nuova versione sui dati vecchi si ottiene un errore critico e **il servizio non riparte**. Con `Restart=on-failure` nello unit file (default), il risultato è un crash-loop infinito e la ricerca va in 500 finché qualcuno non se ne accorge:

> Your database version (1.49.0) is incompatible with your current engine version (1.52.0).

Per intercettare la cosa, [reindex.sh](https://github.com/TurboLabIt/TurboLab.it/blob/main/scripts/reindex.sh) interroga `/health` prima di indicizzare e si ferma con `fxCatastrophicError` (exit 1) se il servizio non risponde: senza questo controllo i comandi `meili:*` fallirebbero uno per uno e lo script terminerebbe comunque con successo, nascondendo il problema nel log del cron.

Per questo `/etc/meilisearch.toml` ([webstackup: config/meilisearch/config.toml](https://github.com/TurboLabIt/webstackup/blob/master/config/meilisearch/config.toml)) contiene:

```toml
upgrade_db = true
```

Con questa opzione l'engine migra il database in-place al primo avvio, senza dump e **senza toccare le API key**: `MEILISEARCH_API_KEY` resta valida, non c'è nulla da aggiornare nei file `.env*`. La migrazione 1.49 ➡ 1.52 (458 MB, 3.864 documenti) ha richiesto 20 ms. Quando non c'è niente da migrare l'opzione è un no-op, quindi può restare attiva in permanenza.

Due avvertenze:

- l'opzione è stata stabilizzata solo in **Meilisearch 1.51** (prima era `--experimental-dumpless-upgrade`) e non è documentata come chiave del file di configurazione. Il parser TOML è strict: su un engine più vecchio il servizio rifiuta di avviarsi con `unknown field upgrade_db`. Va aggiunta solo su box con engine ≥ 1.51. La variabile d'ambiente `MEILI_UPGRADE_DB=true` nello unit file avrebbe lo stesso effetto e un engine più vecchio la ignorerebbe: si è scelto comunque il file TOML, sapendolo.
- `install.sh` scarica `config.toml` da GitHub **al momento dell'installazione**: modificarlo nel repo webstackup vale solo per le installazioni nuove, sui box già in piedi va aggiunto a mano in `/etc/meilisearch.toml`.

---

Il vecchio workaround resta valido come ultima risorsa (l'indice è derivato: [reindex.sh](https://github.com/TurboLabIt/TurboLab.it/blob/main/scripts/reindex.sh) lo ricostruisce da MySQL), ma non dovrebbe più servire:

1. eseguire `webstackup` ➡ `Meilisearch GUI` ➡ `Wipe`
2. aggiornare la nuova API key mostrata a schermo nel file `/var/www/turbolab.it/.env.prod.local` — le API key di default sono **casuali per database**, quindi un wipe le invalida sempre. Una key creata con un `uid` fisso, invece, a parità di *master key* rinasce identica su ogni database
3. lanciare [cache-clear.sh](https://github.com/TurboLabIt/TurboLab.it/blob/main/scripts/cache-clear.sh) per il dump-env
4. lanciare [reindex.sh](https://github.com/TurboLabIt/TurboLab.it/blob/main/scripts/reindex.sh) per rigenerare gli indici


## Documentazione Meilisearch

- [FAQ](https://www.meilisearch.com/docs/learn/resources/faq)
- [Getting started with self-hosted Meilisearch](https://www.meilisearch.com/docs/learn/self_hosted/getting_started_with_self_hosted_meilisearch)
- [/keys](https://www.meilisearch.com/docs/reference/api/keys)
- [Update to the latest Meilisearch version](https://www.meilisearch.com/docs/learn/update_and_migration/updating)


## In precedenza

Al lancio di TLI 2.0, eravamo partiti con [Programmable Search Engine](https://programmablesearchengine.google.com/about/) di Google, modalità "Programmatic Access" (Custom Search JSON API), integrato tramite [Service/GoogleProgrammableSearchEngine.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/GoogleProgrammableSearchEngine.php).

La ricerca ha però smesso di funzionare praticamente subito ([🪲 #73](https://github.com/TurboLabIt/TurboLab.it/issues/73)) a causa del superamento della quota. [Il problema è che](https://developers.google.com/custom-search/v1/overview):

> Custom Search JSON API provides 100 search queries per day for free. If you need more, you may sign up for billing in the API Console. Additional requests cost $5 per 1000 queries, up to 10k queries per day.
