# [Gestione newsletter](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/newsletter.md)

La newsletter di TurboLab.it, chiamata *Questa settimana su TLI*, è una email inviata settimanalmente agli iscritti.

Il mittente della mail è impostato nel servizio [Newsletter.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/Newsletter.php), ed è un *alias* della mailbox `info@tli`.

La newsletter raccoglie i link a tutti i contenuti pubblicati sul sito nel corso della settimana:

- articoli e notizie usciti (o ri-usciti) in home page
- discussioni del forum: iniziate, oppure che hanno ricevuto nuove risposte
- video usciti su YouTube nel corso della settimana, con gli Shorts in fondo ([vedi sotto](#video-di-youtube---la-settimana-poi-gli-shorts))

Ogni volta che viene spedita la newsletter, viene generato e pubblicato automaticamente un articolo sul sito con i medesimi contenuti.


## Informazioni/guida per utenti finali

La guida per utenti finali è disponibile qui: [Ricevere "TurboLab.it" via email: Come dis/iscriversi dalla newsletter](https://turbolab.it/402).

L'archivio completo di tutti gli invii è il [tag "newsletter turbolab.it"](https://turbolab.it/newsletter-turbolab.it-1349).


## La copia web: fuori dai motori di ricerca - noindex,follow

L'articolo che ripete sul sito ogni newsletter è fatto di titoli e primi paragrafi di altre nostre pagine: nei motori di ricerca sarebbe un doppione, e non lo cerca quasi nessuno. Per questo:

- la sua pagina è `noindex,follow` ([Article::getMetaRobots()](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/Cms/Article.php)): resta online per i lettori, e i crawler possono seguirne i link
- non è nella [Sitemap](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/sitemaps.md), né in quella di Google News
- [ShareOnSocialCommand](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Command/ShareOnSocialCommand.php) la condivide sui social, ma non la segnala a IndexNow

⚠️ A riconoscerla è `isNewsletter()`, dal titolo (`Newsletter::TITLE`), non dal tag "newsletter turbolab.it": quello ce l'ha anche la guida all'iscrizione, che nei motori di ricerca deve restare. Cambiare `Newsletter::TITLE` riporterebbe nei motori di ricerca tutte le newsletter già uscite.


## Priorità

Le priorità principali nella gestione della newsletter sono:

- **automazione totale**: generazione e invio devono avvenire automaticamente, senza bisogno di alcuna conferma o interventi esterni
- offrire a quanti più utenti possibile l'occasione di ricevere la newsletter almeno una volta, di modo che possano valutare se interessa
- **NO SPAM**! Chi non vuole la newsletter non deve riceverla, senza ostacoli o ritardi


## Iscrizione alla newsletter

L'iscrizione alla newsletter dei singoli utenti è gestita tramite l'attributo `Gli amministratori possono inviarti email`, nativo di phpBB e [accessibile da ogni utente tramite il proprio pannello di controllo sul forum](https://turbolab.it/forum/ucp.php?i=174) (scheda `Preferenze`, gruppo `Preferenze globali`).

![image](https://turbolab.it/immagini/max/ricevere-turbolab.it-via-email-come-dis-iscriversi-newsletter-iscrizione-newsletter-2480.img)

Non è dunque possibile "registrarsi alla newsletter" senza "registrarsi al forum" ([issue #18](https://github.com/TurboLabIt/TurboLab.it/issues/18)).

È però possibile che un utente registrato al forum scelga di non ricevere la newsletter.

L'iscrizione alla newsletter viene attivata per la prima volta al momento della registrazione al forum, poiché l'attributo in questione è valorizzato di default a `true` per impostazione predefinita di phpBB.


## Visualizzazione in anteprima

È possibile visualizzare in anteprima la prossima uscita della newsletter tramite la pagina [/newsletter/anteprima](https://turbolab.it/newsletter/anteprima):

- se l'utente che visualizza la pagina è loggato al sito ➡ la pagina di anteprima utilizza il suo nome utente e la sua email
- se l'utente NON è loggato ➡ vengono mostrati i dati dell'[utente System](https://turbolab.it/forum/memberlist.php?mode=viewprofile&u=5103). In tal caso il link di dis-iscrizione è quello di System, che il controller tratta a parte: la pagina di esito dice sempre che l'operazione è riuscita, ma l'iscrizione di System non viene mai salvata, e System resta non iscritto. Che l'anteprima mostri a chiunque la newsletter vera, link compresi, è una scelta voluta

La pagina di anteprima non invia nessuna email, ma mostra soltanto il contenuto nel browser web. È linkata nel footer di ogni pagina del sito (*Anteprima newsletter*). Risponde con `X-Robots-Tag: noindex, nofollow`, perché contiene il link di dis-iscrizione di chi la guarda: per chi non è loggato, crawler compresi, quello di System, con un token nuovo a ogni visita; anche i link agli articoli passano da `/newsletter/open` con un token di System.

Per questo [robots.txt](https://github.com/TurboLabIt/TurboLab.it/blob/main/public/misc/robots.txt) tiene i crawler lontani da `/newsletter/open`, scritto senza barra finale: i link sono `/newsletter/open?opener=…&url=…`, e `Disallow: /newsletter/open/` non li bloccherebbe. L'anteprima invece resta aperta ai crawler, per scelta e per sempre: Google l'aveva indicizzata, e la toglie dai risultati solo leggendone il `noindex`, che un `Disallow` gli nasconderebbe ([perché](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/forum-integration.md#pagine-di-servizio-fuori-dai-risultati-di-ricerca)). Anche `/newsletter`, il redirect alla guida, resta aperto ai crawler.


## Link di iscrizione e dis-iscrizione - un clic dall'email ➡ un pulsante sulle pagine

Ogni email contiene il link di dis-iscrizione (due volte nel corpo, più l'header `List-Unsubscribe`): `/newsletter/disiscrizione/{token}`, dove il token è `{"userId": …}` cifrato con l'`Encryptor` (chiave: `APP_SECRET`), diverso a ogni generazione e senza scadenza. Un clic basta a dis-iscriversi, senza conferma: è l'obiettivo **NO SPAM** qui sopra.

Le due pagine di esito, gestite da [NewsletterController](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Controller/NewsletterController.php), offrono l'azione opposta con un **pulsante** (un `<form method="post">`), mai con un link:

- `/newsletter/disiscrizione/{token}` accetta GET (il link dell'email) e POST (il pulsante della pagina di iscrizione)
- `/newsletter/iscrizione/{token}` accetta solo POST (il pulsante della pagina di dis-iscrizione): un GET riceve `405`
- entrambe le pagine sono `noindex,nofollow`

⚠️ Un nuovo link che cambia lo stato di un utente deve portare a una pagina con un pulsante, non agire al GET. Fino al 4 dicembre 2026 le due pagine si linkavano a vicenda, ognuna con un token nuovo, quindi con un indirizzo sempre nuovo: una trappola per crawler. Con i token di System, che l'anteprima dà a chiunque non sia loggato, alcuni ci rimbalzavano dentro di continuo. Nessuna iscrizione è cambiata (System resta non iscritto, vedi sopra, e i token non validi ricevono `400`): il danno era il carico sul server.


## Comando di invio

La newsletter viene spedita periodicamente agli iscritti tramite [prod/cron](https://github.com/TurboLabIt/TurboLab.it/blob/main/config/custom/prod/cron).

Il comando utilizzato è [scripts/newsletter-send.sh](https://github.com/TurboLabIt/TurboLab.it/blob/main/scripts/newsletter-send.sh), che a sua volta esegue [Command/NewsletterSendCommand.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Command/NewsletterSendCommand.php).

**Per inviare manualmente la newsletter** tramite lo script, impartire:

- `bash scripts/newsletter-send.sh`: **non invia nulla**, perché senza `--send-messages` il mailer è bloccato. Prepara la newsletter per i destinatari di test (l'utente System, due account di test degli sviluppatori e due indirizzi di servizi che misurano la *deliverability*, elencati in [UserCollection::loadNewsletterTestRecipients()](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/ServiceCollection/UserCollection.php)) e li elenca
- `bash scripts/newsletter-send.sh --send-messages`: invia davvero, ma solo ai destinatari di test, tramite il transport `newsletter` (vedi sotto). A seconda di come è configurato `MAILER_DSN_NEWSLETTER` nell'ambiente, le mail arrivano alle caselle di test oppure su [mailtrap.io](https://mailtrap.io/inboxes/974437/messages)
- **⚠⚠** `bash scripts/newsletter-send.sh --real-recipients --send-messages`: invia la newsletter a tutti gli iscritti, come fa il cron. Solo in produzione: negli altri ambienti il comando si ferma con `Cannot use real recipients with hot emails in non-prod environment!`

Con `--local-smtp` le mail passano dall'SMTP del server (`smtp://localhost`) invece che dal transport `newsletter`.

Se viene specificata l'opzione `--dry-run`, il comando non invia nessuna mail (nemmeno con `--send-messages`) e non salva l'articolo sul sito, ma simula solo l'esecuzione della procedura. Senza `--dry-run`, l'articolo viene salvato in produzione solo dall'invio a tutti gli iscritti; negli altri ambienti a ogni esecuzione, con l'ora in fondo al titolo.

> ⚠️ Quando il mailer è bloccato, il report finale segnala come fallito ogni destinatario (`Some items are FAILING!`, messaggio `isBlocked`): è il blocco, non un errore di consegna.


## Invio (SMTP)

La newsletter viene inviata agli iscritti tramite il servizio esterno [SMTP2Go](https://www.smtp2go.com/) (transport `newsletter` in [mailer.yaml](https://github.com/TurboLabIt/TurboLab.it/blob/main/config/packages/mailer.yaml), configurato tramite `MAILER_DSN_NEWSLETTER`).

---

Per un periodo si è usato [Postmark](https://postmarkapp.com/), abbandonato dopo che ha silenziosamente smesso di inviare per un certo periodo di tempo.

In origine, si inviava direttamente dall'SMTP del server (per non dipendere da terzi, risparmiare sui costi e non condividere gli indirizzi degli iscritti), e questo sarebbe ancora oggi il metodo preferito. Ma si è rivelato impossibile ottenere un tasso di *delivery* accettabile: nonostante SPF, DKIM, DMARC, PTR e nessuna presenza in blacklist, è chiaro che questa modalità è divenuta impossibile. Vedi anche [Gestione blacklist Cloudmark](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/email-blacklist-cloudmark.md).


## Gestione email con errori (bounce)

Quando la mailbox collegata all'invio della newsletter (`newsletter@tli`) riceve una *Delivery status notification* in risposta all'invio di una email:

1. un filtro impostato nella webmail inoltra il messaggio verso una casella dedicata su [gmx.com](https://www.gmx.com/)
2. il comando [scripts/email-bounce-manager.sh](https://github.com/TurboLabIt/TurboLab.it/blob/main/scripts/email-bounce-manager.sh) (ovvero [Command/EmailBounceManagerCommand.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Command/EmailBounceManagerCommand.php)) si collega alla casella GMX via IMAP, estrae gli indirizzi problematici e li dis-iscrive

Tale comando viene eseguito quotidianamente via [prod/cron](https://github.com/TurboLabIt/TurboLab.it/blob/main/config/custom/prod/cron), ma può anche essere lanciato manualmente.


## Tecnologie utilizzate per il template HTML

- il template della newsletter ([newsletter/email.html.twig](https://github.com/TurboLabIt/TurboLab.it/blob/main/templates/newsletter/email.html.twig)) utilizza il CSS fornito da [📚 Foundation for Emails](https://get.foundation/emails.html)
- il markup del template HTML è scritto in [📚 Inky](https://get.foundation/emails/docs/inky.html)
- il CSS viene spostato *in-line* tramite il filtro `inline_css`, fornito da `twig/cssinliner-extra`
- il post-processing ("building") di Inky in HTML viene svolto dal filtro Twig `inky_to_html`, fornito da `twig/inky-extra`


## Video di YouTube - la settimana, poi gli Shorts

La sezione `Ultimi video` mostra i video usciti negli ultimi 7 giorni, fino al momento dell'invio: la stessa finestra degli articoli e delle discussioni del forum. Li prende [Newsletter::loadVideos()](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/Newsletter.php) dalla lista di [YouTubeChannelApi::getLatestVideos()](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/YouTubeChannelApi.php), chiesta con 50 risultati: il massimo di una chiamata `playlistItems.list`. È una voce di cache diversa da quella di homepage e social, che ne chiedono 10 ([durate della cache](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/youtube.md#da-dove-arrivano-i-video---appserviceyoutubechannelapi)).

Per ogni video, dal più recente:

1. il titolo
2. la miniatura `maxres` di YouTube (1280x720), a tutta larghezza; la `high`, un 480x360 con una banda nera sopra e una sotto, solo per un video che non ha la `maxres`. L'immagine ha `width="548"`, la larghezza della colonna, perché Outlook ignora il `max-width` e la mostrerebbe a 1280 pixel
3. il primo paragrafo della descrizione, fino alla prima riga vuota
4. il pulsante `Guarda il video`

Nella versione web il player prende il posto della miniatura, e un link `» Guarda il video:` quello del pulsante, come il `» Leggi:` degli articoli: l'articolo passa dal filtro dell'editor, che non ammette pulsanti.

Gli Shorts vengono dopo tutti gli altri video, anche se più recenti, come semplice elenco di link. La playlist dei caricamenti non li distingue: li riconosce [YouTubeChannelApi::getShortIds()](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/YouTubeChannelApi.php), da durata e proporzioni ([la regola](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/youtube.md)). La risposta resta in cache 17 minuti come la lista, perché l'anteprima è aperta a chiunque e ogni visita farebbe una chiamata. Se `videos.list` fallisce, gli Shorts escono come gli altri video. Le playlist automatiche `UUSH` (solo Shorts) e `UULF` (solo video lunghi) li distinguono anche loro, e il 2026-12-13 rispondevano giuste, ma YouTube non le documenta.

Una settimana senza video lo dice, come per articoli e forum: `🎥 Questa settimana non sono stati pubblicati nuovi video.` Lo stesso quando YouTube non risponde e non c'è una sua risposta salvata su disco: la newsletter esce comunque. In fondo alla sezione c'è sempre il link al canale, [YouTubeChannelApi::CHANNEL_URL](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/YouTubeChannelApi.php), lo stesso del footer e della homepage: con `?sub_confirmation=1` YouTube propone l'iscrizione al canale.

Test: [tests/Smoke/NewsletterVideosTest.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Smoke/NewsletterVideosTest.php) (email e versione web, con un YouTube simulato che passa dal parser vero), [tests/Smoke/YouTubeFailureTest.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Smoke/YouTubeFailureTest.php) e [tests/Smoke/YouTubeChannelApiTest.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Smoke/YouTubeChannelApiTest.php), che riconosce uno Short su una risposta vera di `videos.list`, registrata.


## Spotlight per la versione web

L'articolo pubblicato sul sito corrispondente a ogni newsletter richiede uno spotlight. La procedura di generazione sceglie automaticamente un'immagine fra quelle definite in [Image::IDS_NEWSLETTER_SPOTLIGHT](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/Cms/Image.php).

Tali immagini sono state generate manualmente tramite AI:

Caricare questa immagine: https://turbolab.it/images/logo/2013/turbolab.it-2013-finale-tiny.png (il logo di sempre: `turbolab.it.png` segue la stagione, e a dicembre è quello natalizio) e aggiungere il seguente prompt:

> Genera l'immagine di un'ipotetica newsletter cartacea spedita dal sito "TurboLab.it". Come logo/titolo, usa l'immagine che ti allego.
> Il tema della newsletter deve essere "Guide PC, Windows, Linux, Android e Bitcoin". Assicurati che siano presenti immagini di computer, laptop e tablet dall'aspetto moderno. Presta la MASSIMA ATTENZIONE a non distorcere i caratteri.
> La newsletter è appoggiata sul tavolo di una scrivania da ufficio, con una luce calda e accogliente.
> Le dimensioni complessive dell'immagine generata devono essere esattamente 1920x1080 pixel. L'immagine generata deve essere fotorealistica e ad alta definizione.


## Rilevazione dei click sui link

Vogliamo fare il possibile per disattivare immediatamente l'invio della newsletter a coloro che non la vogliano ricevere.

Oltre ai link di dis-iscrizione presenti nel corpo di ogni email, l'obiettivo è auto-annullare l'iscrizione di chi non clicca alcun link per molti mesi consecutivi.

Allo scopo, ogni link della newsletter verso il sito è inserito come parametro della pagina `/newsletter/open`. I link a YouTube (i video e il canale) vanno invece diretti, e un click su di essi non viene registrato: `/newsletter/open` reindirizza solo ai domini del sito (`UrlGenerator::INTERNAL_DOMAINS`). Tale pagina riceve due parametri:

1. `opener=...`: è la versione crittografata dell'ID utente al quale è stata inviata la specifica mail
2. `url=...`: è l'URL "finale" che deve essere mostrato quando l'utente clicca su quel link

Un esempio (non-funzionante) del link che conduce alla homepage è il seguente:

`https://turbolab.it/newsletter/open?opener=Mg...pw%3D&url=https%3A%2F%2Fturbolab.it`

La pagina `/newsletter/open` si occupa di:

1. de-crittografare il parametro `opener=`, ricavando l'ID dell'utente
2. inserire/aggiornare il record relativo all'utente nella tabella `newsletter_opener`
3. eliminare l'eventuale record presente nella tabella `newsletter_expiring_warn` che indica la data nella quale l'utente è stato avvisato che la sua iscrizione sarebbe stata disattivata a breve per inattività
4. effettuare un redirect verso l'URL "reale", presente nel parametro `url=`


## Avviso di imminente dis-iscrizione automatica 🔧 *(pianificato, non ancora attivo)*

🛑 Le due variabili `APP_NEWSLETTER_SUBSCRIPTION_EXPIRE_…` di `.env` e la tabella `newsletter_expiring_warn` esistono già, anche se nessuno legge le prime né riempie la seconda: aspettano questa procedura e quella qui sotto, non sono codice morto da rimuovere.

La procedura `NewsletterWarnInactiveCommand` (da creare) si occuperà periodicamente di avvisare gli utenti iscritti alla newsletter, ma che non clicchino su alcun link da molto tempo, che la loro iscrizione sarà annullata, se non la confermano.

**Vogliamo minimizzare l'invio di queste email**, che creano comunque "rumore" nella casella dell'utente e sono per lo più inviate come cortesia nei confronti di utenti che, per altro, o hanno abbandonato la mailbox in questione oppure non sono interessati alla newsletter.

La procedura inizia con un'attività di manutenzione che consiste nell'estrarre tutti gli utenti NON iscritti alla newsletter. Per ognuno di loro:

- viene eliminata ogni riga dalla tabella `newsletter_opener`
- viene eliminata ogni riga dalla tabella `newsletter_expiring_warn`

Da questa situazione "pulita", la procedura seleziona gli utenti che soddisfino tutti i seguenti criteri:

- sono iscritti al sito da almeno [APP_NEWSLETTER_SUBSCRIPTION_EXPIRE_WARN_MONTHS](https://github.com/TurboLabIt/TurboLab.it/blob/main/.env) mesi
- sono iscritti alla newsletter
- non hanno una entry nella tabella `newsletter_opener` aggiornata prima di [APP_NEWSLETTER_SUBSCRIPTION_EXPIRE_WARN_MONTHS](https://github.com/TurboLabIt/TurboLab.it/blob/main/.env) mesi fa
- non hanno una entry nella tabella `newsletter_expiring_warn`

A ognuno degli utenti selezionati, la procedura invia una email di avviso: "se non confermi l'iscrizione alla newsletter cliccando sul link presente nella mail stessa, verrai dis-iscritto". Il link proposto usa `/newsletter/open` per condurre a una pagina di conferma.

La procedura salva poi una entry relativa all'invio nella tabella `newsletter_expiring_warn`, di modo che l'utente non venga avvisato nuovamente alla prossima esecuzione.


## Auto-annullamento dell'iscrizione 🔧 *(pianificato, non ancora attivo)*

La procedura `NewsletterUnsubscribeInactiveCommand` (da creare) si occuperà periodicamente di estrarre tutti gli utenti che abbiano una entry nella tabella `newsletter_expiring_warn` più vecchia di [APP_NEWSLETTER_SUBSCRIPTION_EXPIRE_AFTER_WARN_MONTHS](https://github.com/TurboLabIt/TurboLab.it/blob/main/.env). Ognuno di questi utenti:

- viene dis-iscritto dalla newsletter
- riceve una email che lo informa della dis-iscrizione e offre un link per ri-iscriversi (⚠️ `/newsletter/iscrizione/{token}` accetta solo POST: il link deve portare a una pagina con il pulsante, vedi *Link di iscrizione e dis-iscrizione*)

Come parte della procedura di dis-iscrizione vengono inoltre eliminate tutte le righe relative dalle tabelle `newsletter_opener` e `newsletter_expiring_warn`.
