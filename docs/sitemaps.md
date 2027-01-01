# [Generazione delle Sitemap](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/sitemaps.md)

Gli URL dei contenuti di TurboLab.it (sito e forum) devono essere indicizzati all'interno di una [📚 Sitemap XML](https://www.sitemaps.org/protocol.html).

Il protocollo Sitemap impone un limite massimo al numero di URL indicizzabili da ogni singolo file. Tale limite è inferiore al numero di URL presenti su TLI. Di conseguenza, è necessario suddividere gli URL in molteplici file, che saranno poi indicizzati a loro volta da un "Sitemap index file".

**Quando si parla della "Sitemap di TLI" si fa riferimento a questo "Sitemap index file"**, non ai singoli file parziali.


## URL

La Sitemap di TLI è raggiungibile all'URL [https://turbolab.it/sitemap/sitemap.xml.gz](https://turbolab.it/sitemap/sitemap.xml.gz)

L'URL è indicato ai crawler tramite [robots.txt](https://github.com/TurboLabIt/TurboLab.it/blob/main/public/misc/robots.txt).


## Path su filesystem

I file che compongono la Sitemap sono salvati fisicamente nella cartella `var/sitemaps/`, ma esposti sul web dalla *location /sitemap/* presente in [config/custom/nginx.conf](https://github.com/TurboLabIt/TurboLab.it/blob/main/config/custom/nginx.conf).


## File compressi e non-compressi.

Il protocollo Sitemap prevede che i file possano essere compressi (gzip).

La procedura che genera la Sitemap si occupa automaticamente di creare le Sitemap già in versione gzippata.

**Nei soli ambienti non-prod** le Sitemap non-compresse vengono comunque salvate su disco per semplificare il debug. Nell'ambiente di prod, invece, **questi file non-compressi non sono disponibili**.


## Paginazione esclusa

Da [📚 SEO-Friendly Pagination: A Complete Best Practices Guide](https://www.searchenginejournal.com/technical-seo/pagination/):

> **Don’t Include Paginated Pages in XML Sitemaps**
> While paginated URLs are technically indexable, they aren’t an SEO priority to spend crawl budget on.
> As such, they don’t belong in your XML sitemap.

Il relativo codice è dunque stato rimosso. In caso fosse necessario ripristinarlo, vedi [revision a040efc](https://github.com/TurboLabIt/TurboLab.it/blob/a040efcdb3f3fb75fef64560524f6354f8016938/src/Command/SitemapGeneratorCommand.php#L136)


## Solo i tag indicizzabili

Dei tag, la Sitemap elenca solo quelli la cui pagina può comparire nei motori di ricerca ([TagRepository::findForSitemap](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Repository/Cms/TagRepository.php)). Restano fuori:

- i tag sostituiti da un altro (`tag.replacement_id`): la loro pagina risponde con un redirect 301 a quella del sostituto. Lo assegna ogni notte [TagAggregatorCommand](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Command/TagAggregatorCommand.php), che sposta sul sostituto anche gli articoli
- i tag senza nemmeno un articolo già uscito: la loro pagina è `noindex` ([templates/archive/index.html.twig](https://github.com/TurboLabIt/TurboLab.it/blob/main/templates/archive/index.html.twig))

Un tag nuovo entra quindi nella Sitemap alla prima [generazione](#comando-di-generazione) dopo l'uscita del suo primo articolo. Anti-regressione: [SitemapGeneratorTest](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/ZZ_Commands/SitemapGeneratorTest.php).


## Gli articoli, tranne le newsletter

Degli articoli, la Sitemap elenca tutti quelli pubblicati, tranne le copie web della newsletter: la loro pagina è `noindex` ([ArticleCollection::loadForSitemap()](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/ServiceCollection/Cms/ArticleCollection.php)). Il perché, e come si riconoscono, è in [Gestione newsletter](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/newsletter.md#la-copia-web-fuori-dai-motori-di-ricerca---noindexfollow).


## Topic del forum: solo l'indirizzo della pagina

I link del sito ai topic del forum finiscono con un frammento (`#p104454`), che apre la pagina sul primo messaggio. Nella Sitemap non c'è ([ForumUrlGenerator::generateTopicCanonicalUrl](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/PhpBB/ForumUrlGenerator.php)): una Sitemap elenca pagine, e per i motori di ricerca la pagina è quella senza frammento, la stessa del `canonical` di phpBB.


## Sitemap di Google News: costruita a ogni richiesta - /sitemap/news.xml

[/sitemap/news.xml](https://turbolab.it/sitemap/news.xml) non è uno dei file generati: la costruisce Symfony ([FeedController::newsSitemap()](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Controller/FeedController.php)), e in [config/custom/nginx.conf](https://github.com/TurboLabIt/TurboLab.it/blob/main/config/custom/nginx.conf) ha una `location =` tutta sua, altrimenti nginx la cercherebbe in `var/sitemaps/`. Elenca gli articoli usciti negli ultimi due giorni, gli unici che Google News considera, tranne le newsletter e gli articoli sponsorizzati.

- ha lo stesso tag di cache dei feed (`app_feed`): un articolo pubblicato adesso c'è subito, uno programmato entro 10 minuti dalla sua data, senza aspettare la notte
- quando in due giorni sono usciti solo newsletter e articoli sponsorizzati è vuota: è giusto così, e le linee guida di Google lo permettono

La pagina di un articolo porta poi ciò che Notizie principali, Google News e Discover leggono: `max-image-preview:large` nei meta robots, `og:type=article` con i meta `article:*`, e i dati strutturati JSON-LD (`NewsArticle` per le news, `Article` per gli altri formati) di [Article::getStructuredData()](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/Cms/Article.php). ⚠️ Il template stampa il JSON-LD con `|raw` apposta: `getStructuredDataJson()` lo ha già reso sicuro dentro uno `<script>`, e un altro escape lo romperebbe. Quali date contengono, prima e dopo l'uscita, lo dice [article-publishing.md](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/article-publishing.md).

Anti-regressione: [SeoNewsTest](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Smoke/SeoNewsTest.php), che legge la Sitemap a un'ora simulata: una vuota passerebbe qualunque controllo.


## Nessuna segnalazione (ping) ai motori

La vecchia pratica di inviare un "ping" ai motori di ricerca dopo l'aggiornamento della sitemap [📚 non è più necessaria, né possibile](https://developers.google.com/search/blog/2023/06/sitemaps-lastmod-ping). I singoli articoli appena usciti vengono invece segnalati con [IndexNow](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/social-network-sharing.md#indexnow-gli-articoli-del-run-ai-motori-di-ricerca---appserviceindexnow) (Bing e altri, non Google).


## Sitemap all'interno di una cartella...?

Da specifiche, il dominio degli URL di una Sitemap posizionata in una cartella inizia dalla cartella stessa, e non può contenere URL relativi alla root o ad altre cartelle.

[📚 sitemaps.org](https://www.sitemaps.org/protocol.html#location):

> A Sitemap file located at http://example.com/catalog/sitemap.xml can include any URLs starting with http://example.com/catalog/ but can not include URLs starting with http://example.com/images/

[📚 Google Search Central](https://developers.google.com/search/docs/crawling-indexing/sitemaps/large-sitemaps?hl=en#sitemap-index-best-practices):

> Sitemaps that are referenced in the sitemap index file must be in the same directory as the sitemap index file, or lower in the site hierarchy. For example, if the sitemap index file is at https://example.com/public/sitemap_index.xml, it can only contain sitemaps that are in the same or deeper directory, like https://example.com/public/shared/....

In realtà, *Google Search Console* non segnala alcuna violazione. Inoltre, l'esperienza diretta e le testimonianze su *Stack Exchange* (rif.: [Can a sitemap index file list sitemaps in a different directory?](https://webmasters.stackexchange.com/a/23933/87608), [Does sitemap.xml have to be in the root directory?](https://webmasters.stackexchange.com/q/29564/87608)) confermano che questa restrizione o non è implementata, oppure la presenza dell'URL nel file [robots.txt](https://github.com/TurboLabIt/TurboLab.it/blob/main/public/misc/robots.txt) la disattiva similmente a quanto avviene per il *cross submit*.


## Comando di generazione

La Sitemap viene generata quotidianamente, in notturna, tramite [cron](https://github.com/TurboLabIt/TurboLab.it/blob/main/config/custom/cron), e alla fine di ogni deploy da [scripts/cache-clear.sh](https://github.com/TurboLabIt/TurboLab.it/blob/main/scripts/cache-clear.sh), insieme all'indice del [motore di ricerca](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/search.md).

Il comando utilizzato è [scripts/sitemap-generate.sh](https://github.com/TurboLabIt/TurboLab.it/blob/main/scripts/sitemap-generate.sh), che a sua volta esegue [Command/SitemapGeneratorCommand.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Command/SitemapGeneratorCommand.php).

La procedura genera dapprima i file nella cartella temporanea `var/sitemaps_new/`. Solo se la generazione termina correttamente questa cartella sostituisce la "vera" `var/sitemaps/`.

Con l'opzione `--dry-run` il comando genera i file in una cartella tutta sua, nuova a ogni esecuzione, dentro la cartella temporanea di sistema (`/tmp/SitemapGenerator-dry-run-…/`): ne stampa il percorso e ve li lascia, per poterli esaminare. `var/sitemaps_new/` e `var/sitemaps/` restano come sono, e il sito continua a servire la Sitemap precedente. La cartella non viene cancellata dal comando: va rimossa a mano quando non serve più. Anti-regressione: [SitemapGeneratorTest](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/ZZ_Commands/SitemapGeneratorTest.php).
