# [Integrazione fra sito e forum](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/forum-integration.md)

Per generare i file necessari all'integrazione fra il sito e phpBB è sufficiente eseguire [scripts/cache-clear.sh](https://github.com/TurboLabIt/TurboLab.it/blob/main/scripts/cache-clear.sh).


## Estensioni phpBB custom

Le estensioni phpBB sviluppate per TurboLab.it vivono in [src/Forum/ext-turbolabit/](https://github.com/TurboLabIt/TurboLab.it/tree/main/src/Forum/ext-turbolabit); un unico symlink (`public/forum/ext/turbolabit` ➡ `src/Forum/ext-turbolabit`, creato da [cache-clear.sh](https://github.com/TurboLabIt/TurboLab.it/blob/main/scripts/cache-clear.sh)) le espone tutte a phpBB:

- **forumintegration** — inietta nel forum le personalizzazioni del sito: per esempio l'header/menu e il footer del sito attorno alle pagine del forum, pulsanti extra sui post, pulsante per inserire il link a un articolo, ...; e tiene le pagine di servizio fuori dai risultati di ricerca (sotto)
- **httpsonimg** — forza l'HTTPS sulle immagini ospitate su una whitelist di domini
- **unreadpostslink** — link sempre visibile a *Messaggi non letti* e *Segna tutti come letti*; la voce *I tuoi argomenti* fra i *Collegamenti rapidi* (la ricerca di *I tuoi messaggi* limitata al primo post: `sf=firstpost`), con titolo e breadcrumb propri nella pagina dei risultati ([issue #105](https://github.com/TurboLabIt/TurboLab.it/issues/105)). phpBB non ha un evento subito sotto *I tuoi messaggi*: la voce entra con `navbar_header_quick_links_before`, quindi sopra, e una regola in [assets/styles/forum/app.css](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/styles/forum/app.css) nasconde il separatore che phpBB stampa fra le due. Il sito ha la stessa voce nel menu *Forum*
- [(rimossa) tapatalkstripsign](https://github.com/TurboLabIt/TurboLab.it/commit/469c918c498d6c33e10aa4d99be4b2aa4f747db0) — rimuove la firma automatica *"Sent ... via Tapatalk"*

Il core di phpBB non va mai modificato: ogni personalizzazione passa da queste estensioni.


## Implementazione

L'integrazione (estensione `forumintegration`) è gestita tramite:

1. il modulo per phpBB: [src/Forum/ext-turbolabit/forumintegration](https://github.com/TurboLabIt/TurboLab.it/tree/main/src/Forum/ext-turbolabit/forumintegration)
2. i template HTML: [templates/forum](https://github.com/TurboLabIt/TurboLab.it/tree/main/templates/forum)
3. il comando Symfony: [ForumIntegrationBuilder](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Command/ForumIntegrationBuilderCommand.php)

Il modulo per phpBB ha una cartella non versionata: `Forum/ext-turbolabit/forumintegration/styles/prosilver/template/event`.  I file che si trovano in questa cartella vengono iniettati nel tema da phpBB.

Il comando `ForumIntegrationBuilder` provvede dunque a:

1. renderizzare i template Twig dedicati
2. salvare l'output renderizzato nella cartella non-versionata del modulo

⚠️ Gli indirizzi di `forum.css` e `forum.js` finiscono nei file generati come sono in quel momento in `public/build/manifest.json`: con `yarn build` hanno l'hash (`/build/forum.d9e5157a.css`), con `yarn dev` no. Ogni build svuota `public/build/` (`cleanupOutputBeforeBuild()` in [webpack.config.js](https://github.com/TurboLabIt/TurboLab.it/blob/main/webpack.config.js)), quindi dopo un build che cambia quei nomi (`yarn dev` dopo `yarn build` o viceversa, o un `yarn build` che cambia il contenuto del forum) il forum chiede file che non ci sono più e resta senza i suoi stili e script (404), finché non si rigenerano i file e phpBB non ricompila i template: `php bin/console ForumIntegrationBuilder` e `bash scripts/phpbb-cli.sh cache:purge`, oppure tutto [scripts/cache-clear.sh](https://github.com/TurboLabIt/TurboLab.it/blob/main/scripts/cache-clear.sh). Il deploy non ne soffre: `cache-clear.sh` esegue il build prima di `ForumIntegrationBuilder`.

⚠️ In dev, `cache-clear.sh` esegue `ForumIntegrationBuilder` solo dopo aver restituito il progetto allo sviluppatore (il passaggio *chown dev*), perché il comando gira con il suo utente. Fino al 2026-11-18 partiva quando `var/` apparteneva ancora a `webstackup:www-data`, in sola lettura per gli altri, e moriva alla prima riga di log, `The stream or file "/var/www/turbolab.it/var/log/dev.log" could not be opened in append mode: Failed to open stream: Permission denied`, dopo aver già svuotato la cartella dei file generati: il forum restava senza le personalizzazioni del sito finché il comando non veniva rieseguito. I test non se ne accorgevano, perché [IssueTest](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Forum/IssueTest.php) lo riesegue.


## Pagine di servizio fuori dai risultati di ricerca

Le pagine di servizio del forum rispondono `X-Robots-Tag: noindex`: login e registrazione (`ucp.php`), utenti e profili (`memberlist.php`), ricerca, *Chi c'è in linea*, l'editor dei messaggi, moderazione e segnalazioni, la FAQ e la guida BBCode di phpBB (uguali su ogni forum phpBB), i feed, il recupero della password, le liste dei ringraziamenti. Indice, forum e topic restano indicizzabili. L'elenco è in [noindex_listener.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Forum/ext-turbolabit/forumintegration/event/noindex_listener.php), che ascolta `core.common`: phpBB lo lancia su ogni pagina, rotte di `app.php` comprese, prima di qualsiasi output, quindi l'header c'è anche su un redirect o sul 401 dei feed. Le pagine del sito hanno il loro: [NoindexListener](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/EventListener/NoindexListener.php).

[robots.txt](https://github.com/TurboLabIt/TurboLab.it/blob/main/public/misc/robots.txt) continua a bloccare `memberlist.php`, `ucp.php`, i ringraziamenti e i feed: aprirli farebbe girare i crawler fra migliaia di pagine di phpBB (profili, elenchi, un feed per topic), e phpBB, a un crawler che non riconosce, mette l'ID di sessione in ogni link, il che le rende infinite. Le altre pagine di servizio non sono bloccate, e Google ne legge il noindex da solo. Fanno eccezione i tre indirizzi bloccati che Google mostrava ancora il 6 dicembre 2026: un `Allow` chiuso da `$`, che non apre nient'altro, li lascia leggere finché Google, visto il noindex, non li toglie dai risultati; poi l'`Allow` se ne va. ⚠️ Google non legge il noindex di una pagina che robots.txt gli vieta: una pagina bloccata che conosceva resta nei risultati, senza descrizione.

⚠️ Su dev0 nginx aggiunge a ogni pagina un `X-Robots-Tag` suo, solo in dev (`noindex, nofollow, noarchive, …`): [ForumNoindexTest](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Forum/ForumNoindexTest.php) cerca il valore esatto `noindex`, attraverso nginx, perché phpBB non passa dal kernel dei test. Le regole di robots.txt: [RobotsTxtTest](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Smoke/RobotsTxtTest.php).


## 🔗 Vedi anche

- [Commenti agli articoli](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/comments.md)
- [Gestione utenti](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/users.md) — login e autenticazione
- [Integrazione issue GitHub](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/bug.md)
