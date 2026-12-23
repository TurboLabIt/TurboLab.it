# [Video di YouTube sul sito](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/youtube.md)

Questo documento tratta i video del canale YouTube: da dove arrivano le liste, il
[calendario](https://turbolab.it/calendario) e l'autorizzazione che serve per leggere quelli programmati.


## Da dove arrivano i video - App\Service\YouTubeChannelApi

[YouTubeChannelApi](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/YouTubeChannelApi.php) legge la playlist dei caricamenti del canale
(`APP_YOUTUBE_CHANNEL_ID`) in due modi:

- `getLatestVideos()` — gli ultimi video pubblici, per homepage, newsletter e condivisione sui social. Basta la API key
  (`APP_YOUTUBE_API_KEY`)
- `getAllVideos()` — tutti i video, per il calendario. Con la sola API key sono quelli pubblici; con l'autorizzazione
  del proprietario del canale ci sono anche quelli programmati

Un aggiornamento di `getLatestVideos()` è una chiamata a `playlistItems.list` sulla playlist dei caricamenti, che ha l'ID
del canale con `UU` al posto di `UC`: 1 unità, qualunque sia `maxResults`. La lista resta in cache 17 minuti
(`CACHE_MINUTES`), 3 ore se scaricata prima delle 06:00, 170 minuti quando l'API fallisce e viene servita l'ultima risposta
salvata su disco. Fuori da prod basta una risposta salvata da meno di 48 ore, senza chiamare l'API. Ogni numero di
risultati ha la sua voce di cache: homepage e social ne chiedono 10, la newsletter 50.

⚠️ La data di un video è `contentDetails.videoPublishedAt`, cioè quando è uscito, non `snippet.publishedAt`, cioè quando è
entrato nella playlist. Entrano nella lista solo i video pubblici (`status.privacyStatus`).

Un aggiornamento di `getAllVideos()` costa 2 unità ogni 50 video, una per la lista e una per riconoscere gli Shorts (12
chiamate per i 254 di dicembre 2026), più una o due con l'autorizzazione, sulle 10.000 al giorno. La lista resta in
cache 17 minuti (`CACHE_MINUTES`): un video appena programmato compare entro quel tempo. Nel caso
peggiore tutto il sito usa circa il 14% delle unità gratuite: chiamate e durate delle cache restano così per scelta. Se la
quota finisse davvero (YouTube risponde 403), la prima chiamata da ridurre è quella che riconosce gli Shorts
(`getShortIdsUncached()`), rifatta a ogni aggiornamento del calendario.

Quando YouTube non risponde e non c'è una sua risposta salvata su disco, homepage e newsletter escono senza video
([HomeController::getLatestVideosOrNone()](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Controller/HomeController.php)), la condivisione sui social
rimanda i video al run successivo e il calendario mostra solo gli articoli.


## Calendario: tutti i video, anche quelli programmati - /calendario/video

[assets/calendar.js](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/calendar.js) chiede i video una volta sola, tutti insieme, a
[CalendarController::calendarVideos()](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Controller/CalendarController.php). È una richiesta
separata da quella degli articoli, che così non aspettano YouTube e restano al loro posto quando non risponde.

- I video hanno il logo di YouTube al posto del pallino, gli Shorts quello di YouTube Shorts, e si aprono in un'altra
  scheda
- Uno Short, uscito o programmato, si riconosce da durata e proporzioni, perché l'API non lo dice
  (`YouTubeChannelApi::isShort()`): quadrato o verticale e fino a 3 minuti, o fino a 60 secondi se caricato prima del
  2024-10-15. A dicembre 2026 il risultato era identico alla lista Shorts di YouTube. Se quella richiesta fallisce, gli
  Shorts restano nel calendario con il logo degli altri video
- Agli amministratori ogni video, uscito o programmato, si apre in YouTube Studio, pronto da modificare. Chi lo è lo decide
  il server, che solo a loro dà l'ID dei video programmati: per questo `/calendario/video`, a differenza di
  `/calendario/eventi`, non salta il login (`AUTH_IGNORED_ROUTES`)
- Un video programmato lo vedono tutti, come gli articoli futuri: titolo, data e ora, ma **senza link** per chi non è
  amministratore, perché su YouTube è ancora privato
- I video privati senza una data di uscita e quelli non in elenco non escono mai da `getAllVideos()`
- ⚠️ Al proprietario del canale l'API elenca alcuni video due volte (due su 254, sempre gli stessi, a dicembre 2026), cosa
  che con la API key non fa: `getAllVideos()` ne tiene uno per ID
- Nessuno può trascinare un video, nemmeno gli amministratori: la sua data si cambia su YouTube


## Video programmati: serve l'autorizzazione del proprietario - App\Service\YouTubeOAuth

Un video programmato è privato fino alla sua uscita: una API key non lo vede, e YouTube
[non supporta i service account](https://developers.google.com/youtube/v3/guides/authentication). Serve quindi OAuth:
un amministratore autorizza il sito una volta, con l'account del canale, e il sito conserva il *refresh token* in
`var/youtube/oauth-token.json`, leggibile solo dal web server (a ogni deploy lo richiude
[scripts/cache-clear.sh](https://github.com/TurboLabIt/TurboLab.it/blob/main/scripts/cache-clear.sh)). Il permesso richiesto è `youtube.readonly`: il sito legge e non può modificare nulla.

### 1. Preparare il progetto su Google Cloud

Si usa lo stesso progetto della API key.

1. Controllare che la [YouTube Data API v3](https://console.cloud.google.com/apis/library/youtube.googleapis.com) sia attiva
2. Aprire [Google Auth Platform](https://console.cloud.google.com/auth/overview). Se chiede di configurarla: nome dell'app
   `TurboLab.it`, pubblico `External`. Non caricare un logo: farebbe partire la verifica di Google
3. In [Audience](https://console.cloud.google.com/auth/audience) premere `Publish app`, così che lo stato diventi
   `In production`

⚠️ Con lo stato `Testing` il refresh token
[scade dopo 7 giorni](https://developers.google.com/identity/protocols/oauth2#expiration). Un token creato in quello stato
va rifatto dopo il passaggio a `In production`.

### 2. Creare il client OAuth

In [Clients](https://console.cloud.google.com/auth/clients) ➡ `Create client`, di tipo `Web application`, con un
`Authorized redirect URI` per ogni ambiente, barra finale compresa:

````
https://turbolab.it/setup/youtube/auth/code-return-to/
https://next.turbolab.it/setup/youtube/auth/code-return-to/
https://dev0.turbolab.it/setup/youtube/auth/code-return-to/
````

Client ID e client secret vanno nel file `.env.<dev|staging|prod>.local` di ogni ambiente. Il secret va copiato subito:
Google lo mostra per intero solo alla creazione.

````
APP_YOUTUBE_OAUTH_CLIENT_ID=
APP_YOUTUBE_OAUTH_CLIENT_SECRET=
````

### 3. Autorizzare il sito

1. Fare login sul sito come amministratore, con `Ricordami` attivo: il cookie di chi non lo usa è `SameSite=Strict`, il
   browser non lo manda quando si torna da Google, e il sito risponde 401
2. Aprire [/setup/youtube/auth/](https://turbolab.it/setup/youtube/auth/), o il link nell'avviso che gli amministratori
   vedono sul calendario finché manca l'autorizzazione
3. Scegliere l'account e **il canale** di TurboLab.it
4. Google avvisa che l'app non è verificata: `Advanced` ➡ `Go to TurboLab.it (unsafe)`, poi confermare

Si torna sul calendario, già con i video programmati. Ogni ambiente va autorizzato per conto suo.

### Quando qualcosa non va

| Sintomo | Causa |
|---|---|
| `Error 400: redirect_uri_mismatch` (pagina di Google) | l'indirizzo non è tra gli `Authorized redirect URIs`, o manca la barra finale |
| `Non è il canale di TurboLab.it, ma: …` | è stato scelto un altro canale dello stesso account: il sito non salva nulla, si ricomincia |
| `Autorizzazione scaduta o non partita da qui` | la pagina di ritorno è stata ricaricata, o aperta senza passare da `/setup/youtube/auth/` |
| `YouTube: HTTP 403 …` | la YouTube Data API non è attiva nel progetto del client: il messaggio di YouTube lo dice |
| Sul calendario ricompare l'avviso agli amministratori | Google ha rifiutato il token (`invalid_grant`: revocato, scaduto o inutilizzato per sei mesi) e il sito l'ha cancellato: va rifatto il punto 3 |

Finché l'autorizzazione manca o non funziona, nel calendario restano i video pubblici. Un token rifiutato finisce nel log
come errore: `The videos scheduled on YouTube can't be read`.


## 🔗 Vedi anche

- [Procedura di condivisione sui social network](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/social-network-sharing.md) — la condivisione dei video appena usciti
- [Gestione newsletter](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/newsletter.md) — la sezione `Ultimi video`
- [Gestione degli asset frontend](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/assets-frontend.md) — il player della homepage
- [Editor degli articoli e calendario](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/article-editor.md) — il calendario: trascinamento, titoli, icone, fin dove arriva
