# [Integrazione fra sito e forum](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/forum-integration.md)

Per generare i file necessari all'integrazione fra il sito e phpBB è sufficiente eseguire [scripts/cache-clear.sh](https://github.com/TurboLabIt/TurboLab.it/blob/main/scripts/cache-clear.sh).


## Estensioni phpBB custom

Le estensioni phpBB sviluppate per TurboLab.it vivono in [src/Forum/ext-turbolabit/](https://github.com/TurboLabIt/TurboLab.it/tree/main/src/Forum/ext-turbolabit); un unico symlink (`public/forum/ext/turbolabit` ➡ `src/Forum/ext-turbolabit`, creato da [cache-clear.sh](https://github.com/TurboLabIt/TurboLab.it/blob/main/scripts/cache-clear.sh)) le espone tutte a phpBB:

- **forumintegration** — inietta nel forum le personalizzazioni del sito: per esempio l'header/menu e il footer del sito attorno alle pagine del forum, pulsanti extra sui post, pulsante per inserire il link a un articolo, ...; e tiene le pagine di servizio fuori dai risultati di ricerca (sotto)
- **httpsonimg** — forza l'HTTPS sulle immagini ospitate su una whitelist di domini
- **seo** (nel pannello di phpBB: *TurboLab.it Forum SEO*) — descrizioni, anteprime sui social e dati strutturati di indice, forum e topic (sotto)
- **unreadpostslink** — link sempre visibile a *Messaggi non letti* e *Segna tutti come letti*; la voce *I tuoi argomenti* fra i *Collegamenti rapidi* (la ricerca di *I tuoi messaggi* limitata al primo post: `sf=firstpost`), con titolo e breadcrumb propri nella pagina dei risultati ([issue #105](https://github.com/TurboLabIt/TurboLab.it/issues/105)). phpBB non ha un evento subito sotto *I tuoi messaggi*: la voce entra con `navbar_header_quick_links_before`, quindi sopra, e una regola in [assets/styles/forum/app.css](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/styles/forum/app.css) nasconde il separatore che phpBB stampa fra le due. Il sito ha la stessa voce nel menu *Forum*
- [(rimossa) tapatalkstripsign](https://github.com/TurboLabIt/TurboLab.it/commit/469c918c498d6c33e10aa4d99be4b2aa4f747db0) — rimuove la firma automatica *"Sent ... via Tapatalk"*

Il core di phpBB non va mai modificato: ogni personalizzazione passa da queste estensioni.


## Implementazione

L'integrazione (estensione `forumintegration`) è gestita tramite:

1. il modulo per phpBB: [src/Forum/ext-turbolabit/forumintegration](https://github.com/TurboLabIt/TurboLab.it/tree/main/src/Forum/ext-turbolabit/forumintegration)
2. i template HTML: [templates/forum](https://github.com/TurboLabIt/TurboLab.it/tree/main/templates/forum)
3. il comando Symfony: [ForumIntegrationBuilder](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Command/ForumIntegrationBuilderCommand.php)

Il modulo per phpBB ha una cartella non versionata: `src/Forum/ext-turbolabit/forumintegration/styles/prosilver/template/event`. I file che si trovano in questa cartella vengono iniettati nel tema da phpBB.

Il comando `ForumIntegrationBuilder` provvede dunque a:

1. renderizzare i template Twig dedicati, tutti prima di scrivere il primo file: un run che fallisce qui lascia al forum i file che ha
2. salvare l'output renderizzato nella cartella non-versionata del modulo: ogni file viene scritto a parte e poi rinominato sopra quello vecchio
3. eliminare i file degli eventi non più usati

⚠️ Nessuno di quei file può mancare, nemmeno per un istante: una pagina del forum che non ne trova uno muore con `Twig\Error\LoaderError: Unable to find template "@turbolabit_forumintegration/event/overall_header_head_append.html"`. Il deploy ferma nginx e PHP-FPM prima del comando, ma in dev il forum resta aperto. Fino al 2026-12-17 il comando svuotava la cartella e poi la riempiva: durante la suite, che lo esegue con [IssueTest](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Forum/IssueTest.php), ogni tanto falliva un test che in quel momento apriva una pagina del forum. Lo verifica [ForumIntegrationBuilderTest](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Forum/ForumIntegrationBuilderTest.php).

⚠️ Gli indirizzi di `forum.css` e `forum.js` finiscono nei file generati come sono in quel momento in `public/build/manifest.json`: con `yarn build` hanno l'hash (`/build/forum.d9e5157a.css`), con `yarn dev` no. Ogni build svuota `public/build/` (`cleanupOutputBeforeBuild()` in [webpack.config.js](https://github.com/TurboLabIt/TurboLab.it/blob/main/webpack.config.js)), quindi dopo un build che cambia quei nomi (`yarn dev` dopo `yarn build` o viceversa, o un `yarn build` che cambia il contenuto del forum) il forum chiede file che non ci sono più e resta senza i suoi stili e script (404), finché non si rigenerano i file e phpBB non ricompila i template: `php bin/console ForumIntegrationBuilder` e `bash scripts/phpbb-cli.sh cache:purge`, oppure tutto [scripts/cache-clear.sh](https://github.com/TurboLabIt/TurboLab.it/blob/main/scripts/cache-clear.sh). Il deploy non ne soffre: `cache-clear.sh` esegue il build prima di `ForumIntegrationBuilder`.

⚠️ In dev, `cache-clear.sh` esegue `ForumIntegrationBuilder` solo dopo aver restituito il progetto allo sviluppatore (il passaggio *chown dev*), perché il comando gira con il suo utente. Fino al 2026-11-18 partiva quando `var/` apparteneva ancora a `webstackup:www-data`, in sola lettura per gli altri, e moriva alla prima riga di log, `The stream or file "/var/www/turbolab.it/var/log/dev.log" could not be opened in append mode: Failed to open stream: Permission denied`, dopo aver già svuotato la cartella dei file generati: il forum restava senza le personalizzazioni del sito finché il comando non veniva rieseguito. I test non se ne accorgevano, perché [IssueTest](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Forum/IssueTest.php) lo riesegue. Oggi la cartella non resterebbe vuota, ma l'ordine serve ancora: i file rimasti possono chiedere i `forum.css` e `forum.js` di un build che non c'è più.


## Special page - gli script che girano dentro phpBB

Il login, il BBCode e la scrittura di un post richiedono phpBB, che non può girare nello stesso processo di Symfony ([il motivo](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/users.md#login-da-sito-tramite-username-e-password)). Se ne occupano alcuni script PHP indipendenti, in [public/special-pages/](https://github.com/TurboLabIt/TurboLab.it/tree/main/public/special-pages): avviano phpBB con [10_phpbb_start.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/public/special-pages/includes/10_phpbb_start.php) e rispondono a un indirizzo dato da un `rewrite` di [config/custom/nginx.conf](https://github.com/TurboLabIt/TurboLab.it/blob/main/config/custom/nginx.conf). Sono il login e il logout ([Gestione utenti](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/users.md)), i [commenti agli articoli](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/comments.md) e il link alla issue nei post ([Integrazione issue GitHub](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/bug.md)).

- Si raggiungono solo da quei `rewrite`, mai con il nome del file: la `location ^~ /special-pages/` è `internal` ([SpecialPagesInternalOnlyTest](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Security/SpecialPagesInternalOnlyTest.php)). Quelle che chiama solo il backend iniziano con `tliAssertLoopbackOnly()`
- Un file di phpBB si include con il percorso completo (`TLI_PROJECT_DIR . 'public/forum/includes/…'`), non tramite `$phpbb_root_path` e `$phpEx`, che definisce solo `10_phpbb_start.php`
- ⚠️ Le variabili globali di phpBB (`$db`, `$user`, `$auth`, `$phpbb_container`) si dichiarano con un docblock `@var` subito dopo il `require` di `10_phpbb_start.php`. Mai assegnarle a `null` prima: PHPStan rifiuta il `@var` (`varTag.nativeType`) e segnala ogni loro metodo come chiamato su `null`


## Pagine di servizio fuori dai risultati di ricerca

Le pagine di servizio del forum rispondono `X-Robots-Tag: noindex`: login e registrazione (`ucp.php`), utenti e profili (`memberlist.php`), ricerca, *Chi c'è in linea*, l'editor dei messaggi, moderazione e segnalazioni, la FAQ e la guida BBCode di phpBB (uguali su ogni forum phpBB), i feed, il recupero della password, le liste dei ringraziamenti. Indice, forum e topic restano indicizzabili, topic dei commenti compresi: il primo messaggio riporta solo il sommario dell'articolo, quindi non sono un suo doppione. Una nuova pagina di servizio (un'estensione, una versione di phpBB) va aggiunta all'elenco, che è in [noindex_listener.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Forum/ext-turbolabit/forumintegration/event/noindex_listener.php), che ascolta `core.common`: phpBB lo lancia su ogni pagina, rotte di `app.php` comprese, prima di qualsiasi output, quindi l'header c'è anche su un redirect o sul 401 dei feed. Le pagine del sito hanno il loro: [NoindexListener](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/EventListener/NoindexListener.php) lo manda su tutto ciò che sta sotto `/ajax/`, `/editor/` e `/scarica/`, e le special page lo mandano da sé ([00_begin.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/public/special-pages/includes/00_begin.php)). Un file servito con X-Accel-Redirect perderebbe l'header: nginx lo ripete.

[robots.txt](https://github.com/TurboLabIt/TurboLab.it/blob/main/public/misc/robots.txt) continua a bloccare `memberlist.php`, `ucp.php`, i ringraziamenti e i feed: aprirli farebbe girare i crawler fra migliaia di pagine di phpBB (profili, elenchi, un feed per topic), e phpBB, a un crawler che non riconosce, mette l'ID di sessione in ogni link, il che le rende infinite. Le altre pagine di servizio non sono bloccate, e Google ne legge il noindex da solo. Fanno eccezione i tre indirizzi che Google mostrava ancora il 6 dicembre 2026, benché bloccati (la registrazione, una lista di ringraziamenti, il feed di un topic): un `Allow` chiuso da `$`, che non apre nient'altro, glieli lascia leggere. 🛑 L'`Allow` non va tolto nemmeno quando Google, visto il noindex, li ha fatti uscire dai risultati: bloccati di nuovo, potrebbero tornarci, perché altre pagine li linkano (la registrazione, per esempio, è nel footer di ogni pagina del sito). Se Google ne mostra un altro ancora bloccato, si aggiunge un `Allow` allo stesso modo, e resta.

⚠️ Per togliere una pagina dai risultati servono il noindex **e** un robots.txt che la lasci leggere: Google non vede il noindex di una pagina che robots.txt gli vieta, e se la conosce, o la trova linkata, può tenerla nei risultati, senza descrizione. Per questo restano aperti, per scelta e per sempre, anche [`/scarica/`](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/downloadable-files.md) e [l'anteprima della newsletter](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/newsletter.md#visualizzazione-in-anteprima). `/ajax/` e `/editor/` restano invece bloccati: Google non li ha mai mostrati.

⚠️ Su dev0 nginx aggiunge a ogni pagina un `X-Robots-Tag` suo, solo in dev (`noindex, nofollow, noarchive, …`): [ForumNoindexTest](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Forum/ForumNoindexTest.php) cerca il valore esatto `noindex`, attraverso nginx, perché phpBB non passa dal kernel dei test. Le regole di robots.txt: [RobotsTxtTest](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Smoke/RobotsTxtTest.php).


## Descrizioni, anteprime sui social e dati strutturati

L'estensione [seo](https://github.com/TurboLabIt/TurboLab.it/tree/main/src/Forum/ext-turbolabit/seo) aggiunge all'`<head>` di indice, forum e topic ciò che ne leggono i motori di ricerca e i social: la descrizione, l'anteprima dei link (Open Graph) e, nei topic, la discussione come dati strutturati (📚 [DiscussionForumPosting](https://developers.google.com/search/docs/appearance/structured-data/discussion-forum)). Le altre pagine non ne hanno: sono `noindex`. Dal 2026-12-06 prende il posto di *SEO Metadata* (`alfredoramos/seometadata`, fuori da git), i cui dati strutturati Google rifiutava perché senza il testo dei messaggi: `Devi specificare "text", "image" o "video"`. È pensata solo per TurboLab.it, in inglese e per le ultime versioni di phpBB e PHP: scelta voluta.

1. mentre phpBB prepara la pagina di un topic, [listener.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Forum/ext-turbolabit/seo/event/listener.php) ne raccoglie i messaggi uno a uno
2. [post_reader.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Forum/ext-turbolabit/seo/post_reader.php) ricava il testo dall'HTML già pronto per chi ha aperto la pagina, quindi non ci finisce nulla che quel lettore non possa vedere. Lascia fuori le citazioni, che sono parole di altri, e i testi di phpBB (*Codice: Seleziona tutto*)
3. raccolto l'ultimo messaggio, il listener passa tutto al [template](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Forum/ext-turbolabit/seo/styles/all/template/event/overall_header_head_append.html)

Le scelte meno ovvie:

- **Dalla seconda pagina di un topic in poi** i dati strutturati hanno titolo e indirizzo della prima, senza il testo del messaggio iniziale, che lì non c'è; la descrizione è il primo messaggio della pagina, così ognuna ha la sua
- **I commenti a un articolo** hanno i dati strutturati solo se qualcuno ha risposto: il messaggio iniziale presenta l'articolo, che è un contenuto del sito, mentre Google vuole le discussioni degli utenti
- **Al massimo 5.000 caratteri per messaggio**: bastano al 99,5% dei messaggi. Gli altri sono soprattutto log, fino a un milione di caratteri, e raddoppierebbero il peso della pagina
- **Le immagini del sito nei messaggi**, come quella in cima ai commenti di ogni articolo, hanno larghezza e altezza ([image_size_listener.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Forum/ext-turbolabit/seo/event/image_size_listener.php), che le ricava dall'originale in `var/uploaded-assets/`): così il browser ne riserva lo spazio mentre arrivano. Senza, il testo sotto saltava giù durante il caricamento, con un CLS fra 0,07 e 0,10 su desktop, ed era la causa principale misurata del CLS di 0,11 che i Core Web Vitals di Google segnalavano sui topic il 6 dicembre 2026. Le immagini ospitate altrove restano senza: per conoscerne le misure bisognerebbe scaricarle
- **L'immagine dell'anteprima** è la prima del messaggio, o il logo. Mai quelle di `turbolab.it/immagini/`: sono AVIF, che i social non mostrano

⚠️ Il `name` in `composer.json` deve restare `turbolabit/seo`: phpBB accetta un'estensione solo se coincide con la sua cartella, e non ammette trattini. Il nome che si vede nel pannello è `display-name`.

⚠️ Da riga di comando (`bash scripts/phpbb-cli.sh extension:enable …` o `extension:disable …`) phpBB non svuota la propria cache, dal pannello sì. Dopo aver disabilitato così un'estensione che ha dei template, ogni pagina del forum muore con `Uncaught Twig\Error\LoaderError: There are no registered paths for namespace "alfredoramos_seometadata" in "overall_header.html"`, finché non si esegue `bash scripts/phpbb-cli.sh cache:purge`.

⚠️ Un metodo che un listener di un'estensione non usa più va svuotato, non tolto: phpBB conserva l'elenco dei listener nel suo container in cache, e finché non lo ricostruisce con la classe nuova (OPcache può tenere la vecchia) chiama un metodo che non esiste, con un errore fatale su ogni pagina che lancia quell'evento.

⚠️ Su un forum trafficato può non bastare nemmeno il pannello: una richiesta cominciata prima che l'estensione fosse attiva può ricompilare i template senza di lei, e phpBB li tiene così. È successo in produzione il 2026-12-06: estensione attiva, ma nessuna delle sue aggiunte nelle pagine. Si risolve svuotando di nuovo la cache.

[ForumSeoTest](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Forum/ForumSeoTest.php) confronta i dati strutturati con ciò che la pagina mostra, sui topic veri della macchina e attraverso nginx. L'estensione deve essere attiva in quel forum: un database importato da prima che lo fosse in produzione la disattiva, e il test lo dice.


## 🔗 Vedi anche

- [Commenti agli articoli](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/comments.md)
- [Gestione utenti](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/users.md) — login e autenticazione
- [Integrazione issue GitHub](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/bug.md)
