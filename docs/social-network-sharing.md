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

Il token per l'accesso a Facebook è particolamente delicato, in quanto tende a scadere dopo pochi mesi. TLI utilizza un token "never expiring", generato seguendo la tediosa procedura [documentata nel bundle](https://github.com/TurboLabIt/php-symfony-messenger/blob/main/docs/facebook.md).


## Comando di invio

La condivisione sulle piattaforme esterne avviene tramite il comando [social-share.sh](https://github.com/TurboLabIt/TurboLab.it/blob/main/scripts/social-share.sh), che invoca a sua volta [ShareOnSocialCommand](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Command/ShareOnSocialCommand.php).

Il cron lo lancia senza parametri: credenziali ed endpoint vengono letti dal `.env` corrente. A mano servono `--dry-run` (non invia e non registra nulla), `--id=<ID articolo>` (solo quell'articolo) e `--service=<servizio>` (solo i servizi indicati: `telegram`, `facebook`, `x`, `linkedin`).

Fuori da prod, se non c'è nulla di nuovo, il comando condivide 2 articoli e 1 video a caso (sui canali di test), per vedere com'è un post; in prod mai. L'opzione `--cron`, che lo impediva quando anche staging lo lanciava dal cron, non esiste più: una riga di cron vecchia fallisce con `The "--cron" option does not exist.`

Il comando viene eseguito automaticamente tramite [prod/cron](https://github.com/TurboLabIt/TurboLab.it/blob/main/config/custom/prod/cron). 🛑 È fondamentale assicurarsi che l'intervallo di esecuzione configurato nel cron sia lo stesso valorizzato nella costante [ShareOnSocialCommand::EXEC_INTERVAL](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Command/ShareOnSocialCommand.php): è la finestra degli articoli, che altrimenti saltano o escono due volte (i video no: [vedi sotto](#video-di-youtube-condivisi-dal-primo-run-che-li-vede---varshare-on-socialjson)).

ShareOnSocialCommand ha una logica interna per rispettare un "orario del silenzio" (*quiet hours*) e prevenire l'invio dei messaggi di notte. L'orario del silenzio **inizia a mezzanotte** (00:00:00) e finisce alle ore [ShareOnSocialCommand::QUIET_HOURS_END](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Command/ShareOnSocialCommand.php).

- se si tratta della prima esecuzione della mattina, al termine dell'orario del silenzio ➡ condivide tutti gli articoli pubblicati dall'inizio dell'orario del silenzio sino a ora
- se si tratta di una regolare esecuzione periodica ➡ invia gli articoli pubblicati su TLI negli ultimi [ShareOnSocialCommand::EXEC_INTERVAL](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Command/ShareOnSocialCommand.php) minuti.


## Articoli: valutazione dei casi-limite

L'idoneità di un articolo è valutata su un intervallo **semi-aperto**, con i secondi azzerati: `publishedAt >= lowLimit AND publishedAt < highLimit` (vedi [`ArticleRepository::findLatestForSocialSharing`](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Repository/Cms/ArticleRepository.php)), dove:

- `highLimit` = orario del run;
- `lowLimit` = `highLimit` − `EXEC_INTERVAL` (15 min). **Eccezione**: nel primo run del giorno (`08:00`) `lowLimit` = mezzanotte, per recuperare tutto ciò che è stato pubblicato durante le quiet hours.

Escludere `highLimit` (`<`) evita che due run consecutivi condividano lo stesso articolo. Esiti nei casi-limite, con gli attuali `EXEC_INTERVAL` = 15 min e quiet hours `00:00`–`08:00` (`QUIET_HOURS_END` = 8):

| Articolo pubblicato alle | Condiviso dal run | Note |
|---|---|---|
| `12:07:30` | `12:15` | caso normale: rientra in `[12:00:00, 12:15:00)` |
| `12:00:00` (sul quarto d'ora) | `12:15` | `highLimit` è escluso → l'orario esatto va sempre al run *successivo* |
| `12:14:59` | `12:15` | ultimo istante della finestra |
| `12:15:00` (sul quarto d'ora) | `12:30` | come sopra: lo scatto esatto slitta al run successivo |
| `00:00:00` (mezzanotte) | `08:00` (primo run) | incluso: il primo run copre `[00:00:00, 08:00:00)` |
| `07:59:59` (quiet hours) | `08:00` (primo run) | tutto il pubblicato durante le quiet hours è recuperato dal primo run |
| `08:00:00` (fine quiet hours) | `08:15` | escluso dal primo run (`< 08:00:00`), preso dal run delle `08:15` |
| `23:44:59` | `23:45` (ultimo run) | ultimo istante coperto dall'ultimo run del giorno |
| da `23:45:00` a `23:59:59` | 🛑 **nessuno** | l'ultimo run (`23:45`) arriva solo a `23:44:59`; il primo run del giorno dopo riparte da `00:00:00` |

🛑 **Buco di copertura noto**: un articolo pubblicato negli ultimi 15 minuti prima di mezzanotte (`23:45:00`–`23:59:59`) non viene mai condiviso. Da rivedere se si modifica l'orario dei run o delle quiet hours. Lo stesso vale per un run che fallisce: i suoi 15 minuti di articoli non li recupera nessuno. I video non hanno nessuno dei due buchi.


## Video di YouTube: condivisi dal primo run che li vede - var/share-on-social.json

La lista dei video arriva da [YouTubeChannelApi::getLatestVideos()](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/YouTubeChannelApi.php), la stessa voce di cache che usa la homepage (che il cache warmer visita ogni 6 minuti: chi la trova scaduta la riscarica). Ogni aggiornamento è una ricerca nell'API di YouTube: 100 unità delle 10.000 al giorno, quindi 100 ricerche al massimo. Per questo la lista resta in cache 17 minuti di giorno (`CACHE_MINUTES`), 3 ore se scaricata prima delle 06:00, e 170 minuti quando l'API fallisce e viene servita l'ultima risposta salvata su disco.

Un run legge quindi una lista che può essere vecchia, e per i video non usa una finestra di tempo: ricorda in `var/share-on-social.json` (`videosSharedUntil`) la data di pubblicazione dell'ultimo video condiviso, e condivide ogni video della lista pubblicato dopo, dal più vecchio. Un video che la lista in cache non ha ancora esce col primo run la cui lista lo contiene: in ritardo (al più tardi alla scadenza della lista: dopo 17 minuti, alle 09:00 dopo una lista della notte, dopo 170 minuti e comunque quando l'API torna), ma non si perde, nemmeno se pubblicato dopo l'ultimo run della sera.

⚠️ Con la finestra di 15 minuti degli articoli, usata per i video fino al 2026-11, quel video era perso: quando una lista nuova lo mostrava, la finestra del run era già passata oltre. Succedeva anche senza visite, perché la lista di un run (17 minuti) è ancora quella del run successivo (15 minuti dopo), e nessuna durata della cache lo evita, perché una visita alla homepage la riempie in qualsiasi momento. I casi sono riprodotti, con l'orologio e l'API simulati, in [tests/ZZ_Commands/ShareOnSocialTest.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/ZZ_Commands/ShareOnSocialTest.php).

- ogni video è registrato **prima** di essere condiviso: un run che si interrompe a metà non lo ricondivide (al più manca sui servizi che non ha raggiunto);
- se il file non si può scrivere, il run si ferma prima di condividere: altrimenti ogni run successivo condividerebbe di nuovo lo stesso video;
- senza il file (il primo run, o il file cancellato) vale la finestra degli articoli, così ciò che i run precedenti hanno già condiviso non esce di nuovo;
- `--dry-run` e `--service` non lo aggiornano: il video resta al run successivo, che lo condivide su tutti i servizi (anche, di nuovo, su quelli scelti a mano);
- se YouTube non risponde, e non c'è una risposta salvata, il run condivide comunque gli articoli: i video aspettano il run successivo;
- il file sta in `var/`, che il deploy conserva; la cache, lista compresa, viene invece svuotata a ogni deploy.
