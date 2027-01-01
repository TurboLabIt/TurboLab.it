# [Server di sviluppo](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/server-dev.md)

Il "server di sviluppo" è una macchina virtuale, fisicamente separata dal server di produzione. Ogni sviluppatore utilizza un proprio dominio dedicato:

- https://ben:venuto@dev0.turbolab.it
- https://ben:venuto@dev1.turbolab.it
- ...

Questi domini non sono inseriti a DNS. Devono quindi essere inseriti nel [file hosts](https://turbolab.it/1131) in questo modo:

````
78.xxx.yyy.zzz    dev0.turbolab.it dev1.turbolab.it
````

Per accedere in SSH al server di sviluppo è necessario utilizzare [una chiave SSH](https://turbolab.it/3144). Dopo aver scambiato la chiave [creare un nuovo elemento in .ssh/config](https://turbolab.it/3145):

````
Host zzdev
Hostname dev0.turbolab.it
User dev0
Port 30986
#RemoteForward 9003 localhost:9003
````

nota: sostituire a `dev0` il nome utente comunicato. Ad esempio: `dev1` oppure `dev2`.

A questo punto, sarà possibile collegarsi in SSH impartendo:

`ssh zzdev`


## Configurazione server dev

1. seguire [server.md](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/server.md)
2. modificare la porta SSH in `30986`
3. [postfix: external-relay](https://github.com/TurboLabIt/webstackup/blob/master/config/postfix/external-relay-template.md) con account `turbolab.prove@xxx` e relativa "app password"
4. [postfix: redirect-all](https://github.com/TurboLabIt/webstackup/blob/master/config/postfix/redirect-all-template.md) verso `turbolab.prove@xxx`
5. file hosts: `127.0.0.1 dev0.turbolab.it dev1.turbolab.it dev2.turbolab.it`
6. `bash /var/www/turbolab.it/scripts/cache-clear.sh`


## Prove sui dati: cosa è lecito, e le trappole

Il database è una copia di quello di produzione e viene reimportato: qualunque prova è lecita, scritture comprese, e ciò che una prova lascia non è lavoro da finire.

- **⚠️ Le email del forum.** Gli utenti della copia sono quelli veri. Due cose impediscono di scrivere a loro: l'invio spento (`email_enable`), che [db-post-restore.sql](https://github.com/TurboLabIt/TurboLab.it/blob/main/config/custom/dev/db-post-restore.sql) ripristina dopo ogni importazione, e il *redirect-all* di postfix ([punto 4](#configurazione-server-dev)). Prima di un'azione che notifica (una risposta, una citazione, un messaggio privato) si controlla la prima: `bash scripts/phpbb-cli.sh config:get email_enable` deve rispondere `0`. Le email di Symfony finiscono invece su Mailtrap
- **`db-post-restore.sql` non va lanciato a mano**: svuota le sessioni di phpBB, e tutti devono rifare il login
- **Un login rifiutato può essere una password cambiata in produzione** dopo l'ultima importazione. Non si riprova (phpBB conta i tentativi falliti): per vedere una pagina come un certo utente c'è la skill [tli-logged-in-check](https://github.com/TurboLabIt/TurboLab.it/tree/main/.claude/skills/tli-logged-in-check). Per provare il login vero si dà all'account un hash provvisorio, si tiene da parte l'originale e lo si rimette **cercando per ID utente**: phpBB rifà l'hash al primo login, e cercando per hash non si troverebbe più niente
- **Gli articoli non hanno uno storico.** Per vedere il testo com'era prima di una modifica si cerca in una copia vecchia del database, in `backup/db-dumps/` (la pulizia è automatica: quello che c'è varia). `7z x -so <dump>` la legge senza scriverla su disco; ⚠️ l'ordine delle colonne cambia da una copia all'altra, e va letto nel `CREATE TABLE` di ognuna
- **Il testo di un comando è pubblico finché il comando gira**: ogni utente della macchina lo legge in `/proc/<pid>/cmdline`. Password e token non si scrivono mai in un comando (`mysql -p...`, `curl -H`): si mettono in un file con permessi 600, si passano con `programma < file` e si cancella il file


## Xdebug con Visual Studio Code

[📚 Guida Remote Dev con Visual Studio Code](https://turbolab.it/1540)

[📚 Guida Xdebug con Visual Studio Code](https://turbolab.it/3270) | [📚 Troubleshooting](https://turbolab.it/3274)

Il file `.vscode/launch.json` di base è il seguente:

````json
{
    "version": "0.2.0",
    "configurations": [
        {
            "name": "Listen for Xdebug",
            "type": "php",
            "request": "launch",
            "port": 9003,
            //"stopOnEntry": true,
            "pathMappings": {
                "/var/www/turbolab.it/": "${workspaceRoot}"
            }
        }
    ]
}
````

Utilizzando Visual Studio Code è necessario mantenere commentata la riga `#RemoteForward 9003 localhost:9003` presente nella config SSH indicata sopra.


## Xdebug con phpStorm

[📚 Guida Xdebug con phpStorm](https://turbolab.it/3275) | [📚 Troubleshooting](https://turbolab.it/3274)

Utilizzando phpStorm è necessario de-commentare la riga `RemoteForward 9003 localhost:9003` presente nella config SSH indicata sopra.


## Link vendor/turbolabit

Per utilizzare la cartella separata con i package su PC dev Windows:

````shell
rmdir /s /q "D:\Dev\Webdev\turbolab.it-v2\vendor\turbolabit"
mklink /D "D:\Dev\Webdev\turbolab.it-v2\vendor\turbolabit" D:\Dev\Webdev\symfony-vendor-turbolabit-link
````

Su dev0 i link li crea [scripts/cache-clear.sh](https://github.com/TurboLabIt/TurboLab.it/blob/main/scripts/cache-clear.sh): vedi la skill [tli-package-release](https://github.com/TurboLabIt/TurboLab.it/tree/main/.claude/skills/tli-package-release).


## Test automatici - tests/

````bash
bash scripts/test-runner.sh                 # tutta la suite, in parallelo con ParaTest: circa 2 minuti
php bin/phpunit tests/Smoke/HomeTest.php    # un solo file
php bin/phpunit --filter testMethodName     # un solo test
````

La suite si ferma al primo errore e considera errore anche *warning*, *notice* e *deprecation* ([phpunit.dist.xml](https://github.com/TurboLabIt/TurboLab.it/blob/main/phpunit.dist.xml)). [scripts/test-runner.sh](https://github.com/TurboLabIt/TurboLab.it/blob/main/scripts/test-runner.sh) fa anche altro, e lo fa a tutti quelli che usano la stessa macchina:

- riavvia nginx e svuota la cache di Symfony
- alla fine reimposta i permessi e toglie il `+x` a `vendor/bin/*`: gli strumenti si lanciano con `php vendor/bin/...`
- il passo "🚚 Database migration" mostra sempre `Access denied for user 'root'@'localhost'`: l'ambiente di test non legge le credenziali di dev, che i test ricevono invece da [tests/bootstrap.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/bootstrap.php). È normale, e non è mai la causa di un test fallito

⚠️ Non c'è un database di test: i test leggono e scrivono quello di dev, copia di quello di produzione.

Cosa c'è in ogni cartella:

- [BaseT.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/BaseT.php) — la classe base: servizi, login, creazione ed eliminazione degli articoli di prova, controllo di link, immagini e paginatore
- `Smoke/` — le pagine si aprono, link e immagini funzionano, i paginatori tornano
- `Editor/` — salvataggio degli articoli, HTML, Download, immagini
- `Security/` — un test per ogni problema di sicurezza corretto
- `Email/`, `Forum/`, `ZZ_Commands/` — email di notifica, integrazione con phpBB, comandi
- `Convention/` — regole lette dai sorgenti, per ciò che a runtime non si vedrebbe


### Scrivere un test

- **`static::getFactory()` e gli altri metodi con un tipo di BaseT**, mai `getService(Factory::class)`: PHPStan lo vede come `?object` e smette di controllare
- **`loginAsSystem()` e `loginAs($userId)` valgono solo per i servizi.** Una pagina riconosce l'utente dai cookie di phpBB: li prepara `$this->loginBrowserAs($userId)`, e poi ogni `static::$client->request()` è sua. Non `browse()` e `fetchHtml()`, che riavviano il browser e perdono i cookie. Per gli endpoint dell'editor c'è già una classe base, [EditorEndpointBaseT.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Editor/EditorEndpointBaseT.php)
- **Il client dei test non segue i redirect**: uno previsto si controlla con `expectRedirect()`
- **Il client dei test non passa da nginx.** Quello che fanno nginx o le *special page* si prova con richieste HTTP vere al sito; se il sito non risponde, il test si salta da solo
- **L'ora si sposta con `mockTime()`** (`ClockSensitiveTrait`), anche per il "now" del test: [dev-snippet.md](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/dev-snippet.md). In un anno lontano (2036 in [ArticlePlannerTest.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Editor/ArticlePlannerTest.php)) i dati veri non interferiscono. ⚠️ Il `NOW()` di MySQL non la segue
- **Due letture di dati vivi che devono coincidere si fanno in una sola transazione**: gli altri processi scrivono nello stesso momento ([ViewsTest.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Smoke/ViewsTest.php))
- **Un test nuovo va visto fallire**: si rimette il codice sbagliato, si lancia, si ripristina. ⚠️ Se l'errore era nel costruttore di un servizio, dopo il ripristino serve `php bin/console cache:clear`: una pagina aperta nel frattempo può aver compilato il container con l'errore, e Symfony non se ne accorge se il file torna a posto nello stesso secondo


### Isolare i dati di prova

ParaTest esegue più classi insieme, sullo stesso database e sullo stesso indice di ricerca:

- **Mai un articolo esistente in comune fra due classi**: `createFixtureArticle()` ne crea uno, `deleteFixtureArticle()` lo toglie in `tearDown()`. Nasce `KO`, così non compare negli elenchi né nella ricerca
- **Dati che nessun altro deve vedere: una transazione annullata in `tearDown()`**, come in [ArticleLoadingTest.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Editor/ArticleLoadingTest.php). ⚠️ L'indice di ricerca non ne fa parte: gli articoli salvati vanno tolti con `unindexArticles()`
- **Mai `DELETE ... WHERE title LIKE`**, che blocca anche le righe vicine e manda in deadlock le altre classi: `deleteTestArticles()` cerca prima e poi cancella per ID
- **Un comando si prova in una sola classe**: mentre gira blocca sé stesso, e un'altra classe lo troverebbe occupato
- **`tearDown()` cerca i dati per titolo**, non per ID: un endpoint che fallisce dopo aver salvato non restituisce alcun ID


### Risposte HTTP registrate

[YouTubeChannelApiTest.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Smoke/YouTubeChannelApiTest.php) usa `#[UseRecord]` di Symfony, che ripete una risposta vera di YouTube salvata in un file `.har`. Quei file non si committano mai (scelta voluta, `*.har` è in `.gitignore`): su una macchina che non li ha il test fallisce finché non si registrano, con il comando scritto in cima alla classe. Le API che scrivono (social, issue di GitHub) usano invece `MockHttpClient`: registrarle vorrebbe dire pubblicare davvero.


### Quando un test fallisce

- **Quale**: ParaTest conta quelli saltati senza nominarli. L'elenco è in `.phpunit.cache/test-run-history`, alla voce `defects`: 1 saltato, 5 *risky*, 6 *warning*, 7 fallito, 8 errore
- **Appena importato il database di produzione**: gli *smoke test* aprono i dati veri, e su dev non girano i cron che di notte li sistemano. Un articolo con un tag sostituito, ad esempio, fa fallire `TagTest` finché non si lancia `bash scripts/tag-aggregator.sh`
- **A caso, o solo nella suite**: prima si guarda la macchina, con la skill [tli-dev0-doctor](https://github.com/TurboLabIt/TurboLab.it/tree/main/.claude/skills/tli-dev0-doctor)

Due impostazioni sono scelte volute:

- `ignoreIndirectDeprecations` resta attivo: le *deprecation* sollevate dalle dipendenze non fanno fallire la suite, perché non dipendono da noi. Per vederle c'è la skill [tli-deprecations](https://github.com/TurboLabIt/TurboLab.it/tree/main/.claude/skills/tli-deprecations). Fa eccezione ciò che riguarda le classi di `src/`
- il controllo del paginatore apre tutte le pagine, non un campione, anche se è la parte più lenta


## PHPStan e Rector

````bash
bash scripts/phpstan.sh                     # analisi statica di tutto il progetto
php vendor/bin/rector process --dry-run     # cosa cambierebbe Rector: niente, se tutto è a posto
````

PHPStan lavora al livello 6, senza i due controlli che solo un docblock può soddisfare (il contenuto di array e *collection*): scelta voluta, spiegata in [phpstan.dist.neon](https://github.com/TurboLabIt/TurboLab.it/blob/main/phpstan.dist.neon). Quindi:

- un errore si corregge con un tipo nativo, un `instanceof` o un metodo con un tipo, mai con un docblock
- `getRepository()` riceve la classe per esteso (`ArticleEntity::class`), non `static::ENTITY_CLASS`, che PHPStan legge come una stringa qualsiasi
- ogni metodo o proprietà ridefiniti portano `#[\Override]`: `php vendor/bin/phpstan analyse --fix` aggiunge quelli mancanti
- ⚠️ un percorso sulla riga di comando sostituisce quelli del file di configurazione: `analyse src` non controlla `tests/`
- **un errore è noto**, e resta: `FileEditorCollection::loadToDelete()`, inizio di un comando non ancora scritto. Qualunque altro è nuovo

Le regole di Rector che vanno contro lo stile del progetto sono spente una per una, con il motivo, in [rector.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/rector.php).


## 🔗 Vedi anche

- [Dev snippet](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/dev-snippet.md) — le convenzioni del codice, con gli esempi
- [Configurazione server](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/server.md) — l'installazione di base
