# [Procedura di condivisione sui social network](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/social-network-sharing.md)

Gli articoli pubblicati su TurboLab.it devono essere condivisi su piattaforme esterne come:

- social network (Facebook, X (Twitter), ...)
- servizi di messaggistica (WhatsApp, Telegram, ...)

🛑 In realtà, noi dobbiamo sempre **incoraggiare il pubblico** affinché:

- **ci segua tramite servizi indipendenti da terze parti**, come [newsletter](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/newsletter.md) oppure [feed RSS](https://turbolab.it/feed)
- **interagisca con noi tramite [il forum](https://turbolab.it/forum/)**

Ciò detto: le presenze social devono comunque essere alimentate.


## Informazioni/guida per utenti finali

La lista completa dei nostri canali social è esposta [in cima alla colonna della homepage](https://turbolab.it/) (sono le icone nella sezione `Seguici`).

Tra quelle icone c'è anche `Aggiungi TurboLab.it ai preferiti di Google`: da dicembre 2026 Google ha unito le "Fonti preferite" e i "Segui" di Discover nei **Preferiti**, e dà più spazio ai siti scelti dall'utente nelle Notizie principali, nelle risposte AI e in Discover. È un semplice link a `https://www.google.com/preferences/favorites?q=turbolab.it`, non il pulsante di Google, che richiederebbe uno script di `news.google.com` sulle nostre pagine. Le voci di `Seguici`, che sono anche le icone del footer, sono in [FrontendHelper::getFollowUsLinks()](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/FrontendHelper.php). 📚 [Favorites](https://developers.google.com/search/docs/appearance/favorites)

Lo stesso link è anche in ogni articolo pubblicato, subito sopra il testo, in un riquadro che spiega a cosa serve: titolo, una riga su cosa cambia per chi legge, pulsante ([templates/article/google-favorites.html.twig](https://github.com/TurboLabIt/TurboLab.it/blob/main/templates/article/google-favorites.html.twig)). Il pulsante da solo non bastava: chi non conosce i Preferiti di Google non capiva cosa stesse aggiungendo, e a cosa. `Aggiungi ai preferiti` è la traduzione del testo che Google chiede a chi non usa il suo pulsante (`Add to favorites`). Google Analytics registra da solo i clic sui link verso altri siti: l'`id` del pulsante, `tli-google-favorites`, distingue i suoi da quelli su `Seguici` e sul footer, quindi va lasciato com'è. `data-nosnippet` tiene il testo del riquadro fuori dai risultati di Google, dato che viene prima dell'articolo.

Quando il lettore arriva a vedere tutto il pulsante, una striscia LED ne percorre il bordo e finisce con una scintilla sull'icona: una volta sola per ogni apertura della pagina, e mai per chi ha chiesto al sistema operativo di ridurre le animazioni (`prefers-reduced-motion`). La fa partire [assets/js/google-favorites.js](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/js/google-favorites.js), il disegno è l'`<svg>` nel template e i tempi sono in [assets/styles/article.css](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/styles/article.css).


## Lista dei canali di test

Gli ambienti *non-prod* pubblicano gli articoli su canali social di test, diversi da quelli reali. La lista di tali canali è nel file [.env.dev](https://github.com/TurboLabIt/TurboLab.it/blob/main/.env.dev).


## Priorità

Le priorità nella condivisione dei contenuti di TLI sulle pagine social sono:

- **automazione totale**: la condivisione deve avvenire automaticamente, senza bisogno di alcuna conferma o interventi esterni
- **non utilizzare servizi esterni dedicati**

L'indipendenza da servizi esterni, come *Hootsuite* o *dlvrit*, è necessaria per:

1. non dipendere dalla disponibilità di un servizio sul quale non abbiamo alcun controllo
2. evitare di sviluppare integrazioni specifiche con piattaforme che, storicamente, falliscono o chiudono i piani "free" molto rapidamente
3. evitare i costi dei piani a pagamento


## Configurazione

Il sistema sfrutta il bundle Symfony [turbolabit/php-symfony-messenger](https://github.com/TurboLabIt/php-symfony-messenger) per l'effettivo invio dei contenuti alle piattaforme. I vari file `.env` devono quindi essere configurati come documentato nel bundle. Per il resto non c'è nulla da fare.

Un servizio si spegne con `APP_<SERVIZIO>_ENABLED=false` (`TELEGRAM`, `FACEBOOK`, `TWITTER`, `LINKEDIN`; X è spento così, in [.env](https://github.com/TurboLabIt/TurboLab.it/blob/main/.env)). Il comando di invio lo salta senza errori: al posto dell'indirizzo del post ne stampa uno che non esiste e dice perché, come `https://t.me/tlitest/telegram-messenger-is-disable`.

Il token per l'accesso a Facebook è particolamente delicato, in quanto tende a scadere dopo pochi mesi. TLI utilizza un token "never expiring", generato seguendo la tediosa procedura [documentata nel bundle](https://github.com/TurboLabIt/php-symfony-messenger/blob/main/docs/facebook.md).

⚠️ "Never expiring" non vuol dire per sempre: il token non vale più se cambia la password dell'account Facebook che l'ha generato, o per una misura di sicurezza di Facebook. Ogni invio fallisce allora con `Error validating access token: The session has been invalidated because the user changed their password or Facebook has changed the session for security reasons.` e la procedura va ripetuta.

Il token di LinkedIn sta in `var/messenger/linkedin_token_response.json`. A ogni deploy [scripts/cache-clear.sh](https://github.com/TurboLabIt/TurboLab.it/blob/main/scripts/cache-clear.sh) toglie l'accesso a quella cartella a tutti, tranne che ai due utenti che la usano: `webstackup`, con cui il cron condivide e rinnova il token, e `www-data`, con cui il sito salva una nuova autorizzazione. 🛑 Non chiuderla con `0600` a `www-data`, come le chiavi di `var/encryptor/`: il cron non leggerebbe più il token e la condivisione su LinkedIn si fermerebbe.

La versione della Graph API di Facebook è la costante [FacebookPageMessenger::API_VERSION](https://github.com/TurboLabIt/php-symfony-messenger/blob/main/src/FacebookPageMessenger.php) del bundle. Quando una versione scade le chiamate non si fermano: Facebook le esegue con la più vecchia ancora disponibile (la `v20.0`, scaduta il 2026-09-24, girava come `v21.0`). L'e-mail "Upgrade Reminder" di Meta chiede quindi solo di controllare, nei [changelog](https://developers.facebook.com/documentation/development/graph-api/changelog) delle versioni successive, che non cambi nulla per `POST /{page-id}/feed` e `POST /{page-id}/photos`, le uniche chiamate che facciamo, e di aggiornare la costante. Con quale versione gira davvero una chiamata lo dicono gli header della risposta, anche senza token (`facebook-api-version`, e `x-ad-api-version-warning` se la versione è scaduta): `curl -sS -D - -o /dev/null https://graph.facebook.com/v27.0/me`. Ciò che il bundle invia a Facebook è verificato, senza pubblicare nulla, da [tests/ZZ_Commands/ShareOnFacebookTest.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/ZZ_Commands/ShareOnFacebookTest.php).


## Comando di invio

La condivisione sulle piattaforme esterne avviene tramite il comando [social-share.sh](https://github.com/TurboLabIt/TurboLab.it/blob/main/scripts/social-share.sh), che invoca a sua volta [ShareOnSocialCommand](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Command/ShareOnSocialCommand.php).

Il cron lo lancia senza parametri: credenziali ed endpoint vengono letti dal `.env` corrente. A mano servono `--dry-run` (non invia e non registra nulla), `--id=<ID articolo>` (solo quell'articolo) e `--service=<servizio>` (solo i servizi indicati: `telegram`, `facebook`, `x`, `linkedin`, `indexnow`).

Fuori da prod, se non c'è nulla di nuovo, il comando condivide 2 articoli e 1 video a caso (sui canali di test), per vedere com'è un post; in prod mai.
⚠️ `testShareOnSocialCommand`, in [tests/ZZ_Commands/ShareOnSocialTest.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/ZZ_Commands/ShareOnSocialTest.php), esegue il comando vero: su una macchina di sviluppo con i token configurati, ogni esecuzione della suite pubblica davvero sul canale Telegram di test e sulla pagina LinkedIn (dove il post non entra in nessun feed, [vedi sotto](#linkedin-un-post-con-limmagine-non-con-il-link---linkedinpagemessengersendurlwithattachedimage)).

I link condivisi non portano parametri di campagna (`utm_*`), come quelli della newsletter: è una scelta voluta.

Il comando viene eseguito automaticamente tramite [prod/cron](https://github.com/TurboLabIt/TurboLab.it/blob/main/config/custom/prod/cron), ogni 15 minuti dalle 08:00 alle 23:45. Articoli e video non usano una finestra di tempo: ogni run condivide ciò che è uscito dopo l'ultimo articolo e l'ultimo video condivisi, registrati in `var/share-on-social.json` ([vedi sotto](#articoli-condivisi-dal-primo-run-dopo-luscita---varshare-on-socialjson)). La costante [ShareOnSocialCommand::EXEC_INTERVAL](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Command/ShareOnSocialCommand.php) resta la finestra di un run senza record (una macchina nuova, o il file cancellato): 🛑 deve restare uguale all'intervallo del cron, altrimenti quel run salta o ricondivide qualcosa.

ShareOnSocialCommand ha una logica interna per rispettare un "orario del silenzio" (*quiet hours*) e prevenire l'invio dei messaggi di notte. L'orario del silenzio **inizia a mezzanotte** (00:00:00) e finisce alle ore [ShareOnSocialCommand::QUIET_HOURS_END](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Command/ShareOnSocialCommand.php): in prod un run in quelle ore non condivide nulla, e il primo run della mattina condivide tutto ciò che è uscito dopo l'ultimo articolo condiviso, di solito dal run delle 23:45 della sera prima.


## Articoli: condivisi dal primo run dopo l'uscita - var/share-on-social.json

Un run ricorda in `var/share-on-social.json` (`articlesSharedUntil`) l'ultimo articolo condiviso, con la sua data di pubblicazione (`publishedAt`) e il suo `id`, e condivide ogni articolo pubblicato uscito dopo, dal più vecchio. La condizione, in [`ArticleRepository::findLatestForSocialSharing`](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Repository/Cms/ArticleRepository.php), è `(publishedAt > record OR (publishedAt = record AND id > id del record)) AND publishedAt <= ora del run`, in ordine di `publishedAt` e `id`.

- l'`id` distingue gli articoli usciti nello stesso istante (nei dati di prod alcune coppie di articoli hanno la stessa `published_at`, quasi sempre mezzanotte): con la sola data, un run che muore fra i due perderebbe il secondo (`>`) o ricondividerebbe il primo (`>=`);
- ogni articolo è registrato **prima** di essere condiviso, come i video: un run che si interrompe a metà non lo ricondivide (al più manca sui servizi che non ha raggiunto); se il file non si può scrivere, il run si ferma prima di condividere;
- un run arriva al più a 12 ore prima (`ARTICLES_MAX_HOURS_AGO`), qualunque cosa dica il file (il cron fermo per un giorno, un file vecchio ripristinato): l'attesa più lunga fra due run è la notte, dal run delle 23:45 a quello delle 08:00, 8 ore e 15 minuti, 9 e 15 nella notte in cui l'ora torna indietro. 12 ore la coprono anche se falliscono gli ultimi 11 run della sera, e un file vecchio ricondivide al più mezza giornata di articoli. Le 12 ore si contano sul tempo, non sul quadrante (`sub()`, non `modify()`);
- senza `articlesSharedUntil` (una macchina nuova, o il file cancellato) vale una finestra di tempo: dagli ultimi `EXEC_INTERVAL` minuti, contati dal minuto del run, o da mezzanotte per il primo run della mattina. Così ciò che i run precedenti hanno già condiviso non esce di nuovo;
- `--dry-run` e `--service` non lo aggiornano, come per i video; `--id` non lo legge e non lo aggiorna; gli articoli a caso di un run senza novità fuori da prod non lo spostano (possono essere vecchi, o ancora da uscire);
- una data cambiata a mano da un amministratore (il selettore di data e ora nella pagina dell'articolo, o l'articolo trascinato su un altro giorno del calendario: [ArticleEditorController::setPublishedAt](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Controller/Editor/ArticleEditorController.php)) conta come le altre: spostato dopo il record, l'articolo esce sui social col primo run dopo la nuova data, anche se c'era già uscito; spostato prima, nessun run lo condivide più, e resta `--id`;
- `published_at` è un `DATETIME`, cioè l'ora del quadrante di Roma: il record, salvato con il suo offset (`2041-06-12T12:05:00+02:00`), è riportato nel fuso del sito prima della query.

Esiti, con `EXEC_INTERVAL` = 15 min e quiet hours `00:00`–`08:00` (`QUIET_HOURS_END` = 8):

| Articolo pubblicato alle | Condiviso dal run | Note |
|---|---|---|
| `12:07:30` | `12:15` | caso normale |
| `12:15:00` (sul quarto d'ora) | `12:15` | è uscito: `publishedAt <= ora del run` |
| `12:20:00` (programmato) | `12:30` | il run delle `12:15` non lo vede ancora |
| `12:05:00`, e il run delle `12:15` fallisce | `12:30` | il record è fermo all'ultimo articolo condiviso |
| da `23:45:00` a `23:59:59` | `08:00` (primo run) | il primo run riparte dall'ultimo articolo condiviso, non da mezzanotte |
| `07:59:59` (quiet hours) | `08:00` (primo run) | |
| `00:30` dell'ultima domenica di marzo (l'ora va avanti) | `08:00` (primo run) | |
| `23:05` del sabato prima dell'ultima domenica di ottobre (l'ora torna indietro) | `23:15`, una volta sola | |
| più di 12 ore prima del run | 🛑 **nessuno** | il run non arriva così indietro |

🛑 Non tornare a una finestra di tempo, usata fino al 2026-11: perdeva gli articoli usciti dalle 23:45 a mezzanotte e quelli di un run fallito, e nelle due mattine del cambio d'ora sbagliava di un'ora, perché `modify('-N minutes')` conta sul quadrante. I casi sono riprodotti in [tests/ZZ_Commands/ShareOnSocialTest.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/ZZ_Commands/ShareOnSocialTest.php).


## Video di YouTube: condivisi dal primo run che li vede - var/share-on-social.json

La lista dei video è quella di [YouTubeChannelApi::getLatestVideos()](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/YouTubeChannelApi.php), la stessa voce di cache della homepage: può essere vecchia di 17 minuti, di più la notte o quando l'API non risponde ([durate, costi e data dei video](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/youtube.md#da-dove-arrivano-i-video---appserviceyoutubechannelapi)).

Un run legge quindi una lista che può essere vecchia, e per i video non usa una finestra di tempo: ricorda in `var/share-on-social.json` (`videosSharedUntil`) la data di pubblicazione dell'ultimo video condiviso, e condivide ogni video della lista pubblicato dopo, dal più vecchio. Un video che la lista in cache non ha ancora esce col primo run la cui lista lo contiene: in ritardo (al più tardi alla scadenza della lista: dopo 17 minuti, alle 09:00 dopo una lista della notte, dopo 170 minuti e comunque quando l'API torna), ma non si perde, nemmeno se pubblicato dopo l'ultimo run della sera.

⚠️ Con la finestra di 15 minuti, usata per i video fino al 2026-11 come per gli articoli, quel video era perso: quando una lista nuova lo mostrava, la finestra del run era già passata oltre. Succedeva anche senza visite, perché la lista di un run (17 minuti) è ancora quella del run successivo (15 minuti dopo), e nessuna durata della cache lo evita, perché una visita alla homepage la riempie in qualsiasi momento. I casi sono riprodotti, con l'orologio e l'API simulati, in [tests/ZZ_Commands/ShareOnSocialTest.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/ZZ_Commands/ShareOnSocialTest.php).

- ogni video è registrato **prima** di essere condiviso: un run che si interrompe a metà non lo ricondivide (al più manca sui servizi che non ha raggiunto);
- se il file non si può scrivere, il run si ferma prima di condividere: altrimenti ogni run successivo condividerebbe di nuovo lo stesso video;
- senza `videosSharedUntil` (una macchina nuova, o il file cancellato) vale la stessa finestra degli articoli senza record, così ciò che i run precedenti hanno già condiviso non esce di nuovo;
- gli Short elencati in `VIDEOS_ON_FACEBOOK_AS_REELS` non vanno su Facebook, ma solo sugli altri servizi: sulla pagina ci sono già come Reel, cioè con il video caricato lì, e uscirebbero due volte. È una prova, fino a fine febbraio 2027; i Reel li pubblica uno strumento esterno al sito, all'ora in cui lo Short esce su YouTube;
- `--dry-run` e `--service` non lo aggiornano: il video resta al run successivo, che lo condivide su tutti i servizi (anche, di nuovo, su quelli scelti a mano);
- se YouTube non risponde, e non c'è una risposta salvata, il run condivide comunque gli articoli: i video aspettano il run successivo;
- il file sta in `var/`, che il deploy conserva; la cache, lista compresa, viene invece svuotata a ogni deploy.


## LinkedIn: un post con l'immagine, non con il link - LinkedInPageMessenger::sendUrlWithAttachedImage()

Dal 2024 LinkedIn mostra ogni post organico (non a pagamento) con un link a un altro sito come una scheda piccola, qualunque sia l'immagine: miniatura a sinistra, titolo a destra. Solo i post sponsorizzati, o promossi a pagamento, hanno ancora la scheda grande ([LinkedIn Help](https://www.linkedin.com/help/lms/answer/a1689427)). Facebook invece mostra ancora grandi i post con link: ecco perché la stessa immagine lì esce grande.

Per avere l'immagine a tutta larghezza, [ShareOnSocialCommand](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Command/ShareOnSocialCommand.php) pubblica su LinkedIn un post con immagine: [LinkedInPageMessenger::sendUrlWithAttachedImage()](https://github.com/TurboLabIt/php-symfony-messenger/blob/main/src/LinkedInPageMessenger.php) carica la spotlight (dimensione `max`) e scrive nel testo il titolo e, a capo, l'URL dell'articolo. Fino al 2026-12-02 il comando usava `sendUrl()`, cioè il post con link e la scheda piccola.

- un clic sull'immagine apre il visualizzatore di LinkedIn, non l'articolo: all'articolo porta solo il link nel testo;
- il link sta subito sotto il titolo, senza riga vuota: LinkedIn piega un testo lungo dopo le prime righe ("…altro");
- il testo di un post è in formato ["little"](https://learn.microsoft.com/en-us/linkedin/marketing/community-management/shares/little-text-format), dove `| { } @ [ ] ( ) < > # \ * _ ~` sono markup: il pacchetto ne fa l'escape (le parentesi dei titoli, il tag `[DEV]`, un `_` in un URL), quindi gli si passa testo semplice;
- per i video l'immagine è la miniatura `maxres` di YouTube (1280x720), quando c'è: la `high` è un 480x360 con due bande nere, che a tutta larghezza si vedono;
- fuori da prod il post va sulla stessa pagina LinkedIn (l'ID è solo in `.env`), ma è visibile solo agli utenti loggati (`LOGGED_IN`) e non entra in nessun feed (`feedDistribution: NONE`): per vederlo serve l'URL che il comando stampa.

Ciò che il pacchetto invia a LinkedIn, per entrambi i tipi di post, è verificato senza pubblicare nulla da [tests/ZZ_Commands/ShareOnLinkedInTest.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/ZZ_Commands/ShareOnLinkedInTest.php).


## Facebook: un articolo su due come foto, per prova - ShareOnSocialCommand::buildFacebookPhoto()

Su Facebook un articolo esce come link: la scheda con immagine e titolo, senza testo. I link raggiungono pochissime persone, le foto pubblicate a mano circa dieci volte tante. Dal 7 gennaio al 3 febbraio 2027 (`FACEBOOK_PHOTOS_FROM`, `FACEBOOK_PHOTOS_UNTIL`, giorno escluso) gli articoli con ID pari escono quindi come foto, gli altri come sempre: alla fine si confrontano i due gruppi. Prima della prova pari e dispari raggiungevano lo stesso numero di persone. Finito il periodo, tutti tornano da soli a uscire come link.

- il post è lo spotlight con un testo: titolo, link breve, riga vuota, abstract. Il link sta subito sotto il titolo perché Facebook piega un testo lungo dopo le prime righe ("Altro...");
- un clic sull'immagine apre il visualizzatore di Facebook, non l'articolo: all'articolo porta solo il link nel testo;
- l'immagine è in dimensione `reg`, non `max`: è Facebook a scaricarla dal sito, rifiuta i file oltre 4 MB e avverte che un PNG oltre 1 MB [può risultare sgranato](https://developers.facebook.com/docs/graph-api/reference/page/photos/). Le `max` ci arrivano spesso, le `reg` no;
- i video non c'entrano: restano link (o [Reel](#video-di-youtube-condivisi-dal-primo-run-che-li-vede---varshare-on-socialjson));
- il testo è verificato da [tests/ZZ_Commands/ShareOnSocialTest.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/ZZ_Commands/ShareOnSocialTest.php), la chiamata a Facebook da [tests/ZZ_Commands/ShareOnFacebookTest.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/ZZ_Commands/ShareOnFacebookTest.php).


## IndexNow: gli articoli del run ai motori di ricerca - App\Service\IndexNow

[IndexNow](https://www.indexnow.org) avvisa i motori di ricerca che aderiscono (Bing, Yandex, Seznam, Naver, Yep, Amazon; Google no) che un indirizzo è nuovo o cambiato, invece di aspettare che il loro crawler ripassi. Conta soprattutto Bing: il suo indice serve anche DuckDuckGo, Yahoo, Ecosia e le ricerche di Copilot e ChatGPT.

[ShareOnSocialCommand](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Command/ShareOnSocialCommand.php) manda gli articoli di ogni run in una sola richiesta ([App\Service\IndexNow](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/IndexNow.php), endpoint `api.indexnow.org`, che la gira a tutti i motori), dopo i social e prima dei video, che sono indirizzi di YouTube. Non segnala la copia web della newsletter, che è `noindex`. Quindi un articolo arriva ai motori quando arriva sui social, dal primo run dopo la sua data. Solo in prod: altrove sono indirizzi di un sito che i motori non raggiungono, con una chiave che non possono leggere. `--dry-run` non invia nulla, `--service=indexnow` invia solo a IndexNow. Una risposta diversa da 200 (ricevuto) o 202 (ricevuto, chiave ancora da verificare: la prima volta) arriva nel canale Telegram degli errori, e il run prosegue; quegli articoli non vengono rimandati, perché il record è già andato avanti.

La chiave che dimostra che il sito è nostro non va configurata: è un HMAC del `APP_SECRET` dell'ambiente (`IndexNow::getKey()`), quindi ogni ambiente ha la sua e nessuna sta nel repository. Il sito la pubblica a `/{chiave}.txt` ([IndexNowController](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Controller/IndexNowController.php)), con `X-Robots-Tag: noindex`: i motori la leggono lì a ogni invio. Una chiave diversa risponde 404. ⚠️ Se cambia `APP_SECRET`, cambia anche la chiave: nessun problema, i motori verificano la nuova al primo invio. 📚 La chiave API di Bing Webmaster Tools non c'entra: serve solo a leggere i report di Bing.

Test: [tests/ZZ_Commands/ShareOnSocialTest.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/ZZ_Commands/ShareOnSocialTest.php) (una richiesta per run con gli articoli, senza il video né la newsletter, le opzioni, solo prod, un rifiuto che avvisa e non ferma il run) e [tests/Smoke/IndexNowTest.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Smoke/IndexNowTest.php) (il file della chiave, anche attraverso nginx, e la forma della richiesta).
