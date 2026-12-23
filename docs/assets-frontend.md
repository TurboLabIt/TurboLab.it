# [Gestione degli asset frontend](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/assets-frontend.md)

Questo documento tratta la gestione di JS, CSS e icone utilizzate dal tema.


## Asset "regolari" (Webpack Encore) - assets/ ➡ public/build/

1. sorgenti: [assets/](https://github.com/TurboLabIt/TurboLab.it/tree/main/assets)
2. build prodotta da Symfony Webpack Encore (config: [webpack.config.js](https://github.com/TurboLabIt/TurboLab.it/blob/main/webpack.config.js))
3. output: `public/build/`, serviti direttamente da lì (`try_files` di nginx)

Il comando per generare i file è:

- dev: [scripts/watch.sh](https://github.com/TurboLabIt/TurboLab.it/tree/main/scripts/watch.sh)
- staging e prod: [scripts/build.sh](https://github.com/TurboLabIt/TurboLab.it/tree/main/scripts/build.sh) - eseguita automaticamente durante il deploy

`assets/app.js` è l'entry caricato su **ogni pagina** (dal layout base). Le singole pagine hanno poi entrypoint dedicati (`home`, `article`, ...).

Struttura di assets/:

- `*.js` nella radice — gli 11 entry point
- `js/` — moduli JS custom (jQuery + vanilla JS); include `js/ckeditor-plugins/` (i plugin CKEditor 5) e `js/forum/`
- `styles/` — CSS semplice; include il tema `styles/newspark/`, più `styles/forum/` e `styles/email/`
- `images/` — immagini sorgente, copiate in `public/build/images/` durante la build
- `dictionaries/` — `stopwords-it.txt` (elenco di stopword italiane)
- `test/` — fixture HTML per i test dell'editor (encoding/XSS, vedi `tests/Editor/`)
- `themes/2024 newspark/` — archivio originale del tema acquistato, conservato come riferimento


### Cooldown delle dipendenze: niente versioni con meno di 5 giorni

Per lasciare il tempo di scoprire una release compromessa, Yarn scarta le versioni pubblicate da meno di 5 giorni ([.yarnrc.yml](https://github.com/TurboLabIt/TurboLab.it/blob/main/.yarnrc.yml)). Il limite vale solo quando Yarn deve risolvere una versione: quanto è già in `yarn.lock` si installa senza controlli, quindi il deploy non ne risente.

Una modifica a `package.json` va sempre committata insieme a `yarn.lock`. Senza, il deploy deve risolvere la dipendenza e, se tutte le versioni compatibili hanno meno di 5 giorni, `yarn install` fallisce con `All versions satisfying ">=..." are quarantined`: il build si ferma e il sito resta sugli asset precedenti ([vedi sotto](#build-fallito-il-sito-resta-sugli-asset-precedenti)).

Su dev, `npm-check-updates` aggiorna le dipendenze dirette con lo stesso cooldown di 5 giorni (`NPM_CHECK_UPDATES_COOLDOWN`, default di webstackup). Subito dopo, [webstackup](https://github.com/TurboLabIt/webstackup/blob/master/script/node.js/webpack_script_begin.sh) cancella `yarn.lock` e Yarn risolve di nuovo tutte le dipendenze, sempre con il cooldown. `yarn install` non tocca le versioni già nel lock finché rientrano nel loro range: senza questo passaggio le dipendenze indirette restavano ferme alla versione con cui erano entrate nel lock, correzioni di sicurezza comprese. È lo stesso meccanismo di `composer.lock`, che su dev viene cancellato da `scripts/cache-clear.sh`. A differenza di Composer, però, Yarn non scarta le versioni con vulnerabilità note mentre risolve: nei 5 giorni dopo una release di sicurezza l'install non fallisce, installa la versione precedente e la correzione arriva con il primo build dopo il cooldown. Se l'install fallisce per altri motivi, `git checkout yarn.lock` ripristina il lock precedente.


### Build fallito: il sito resta sugli asset precedenti

Un `yarn build` di produzione fallito lascia `public/build/` com'era, `manifest.json` compreso: il sito continua a servire gli asset del build precedente. Durante il deploy, come per un `yarn install` fallito, il deploy arriva comunque in fondo, riavvia i servizi (il build gira con nginx fermo: interrompere tutto lascerebbe il sito offline) e termina in rosso, con exit code 1.

In produzione webpack non scrive nulla se il build ha errori, ma Encore di default scrive `manifest.json` direttamente su disco anche in quel caso. Il manifest finiva così per puntare a file mai generati, o perdeva `build/app.css`: `inline_css('build/app.css')` in `base.html.twig` lanciava un'eccezione e tutte le pagine rispondevano 500, come il 2026-07-15 (`File not found: public//build/app.a7906321.css`). Oggi `app.css` è un file collegato ([vedi sotto](#appcss-un-file-a-parte-non-nellhtml)): lì un manifest rotto lascerebbe le pagine senza stili, mentre i CSS delle singole pagine, ancora inline, darebbero ancora un 500. Per questo [webpack.config.js](https://github.com/TurboLabIt/TurboLab.it/blob/main/webpack.config.js) disattiva quella scrittura in produzione (`writeToFileEmit`): il manifest lo scrive webpack insieme agli altri file, quindi solo se il build riesce. Su dev resta il default di Encore, che serve a `dev-server`.

Dopo un aggiornamento di Encore conviene ricontrollarlo: con un errore di sintassi in `assets/app.js`, `yarn build` deve uscire con 1 e lasciare `manifest.json` identico.


### app.css: un file a parte, non nell'HTML

`app.css` (Bootstrap, il tema, Font Awesome e i nostri stili: oltre 500 KB, un centinaio compressi) è collegato con un `<link>` in [templates/base.html.twig](https://github.com/TurboLabIt/TurboLab.it/blob/main/templates/base.html.twig): il browser lo scarica una volta sola e lo tiene in cache per un anno (il nome contiene l'hash del contenuto). Il foglio di stile della singola pagina (`home.css`, `article.css`, ..., da 1 a 13 KB) resta inline subito dopo, con `inline_css()`: un altro file avrebbe ritardato il primo disegno di ogni visita, e l'ordine della cascata è lo stesso. Fanno eccezione le pagine di chi scrive: `article-edit.css` è un `<link>`, e `/scrivi` carica i suoi due file con un `preload`.

Da luglio a dicembre 2026 era inline anche `app.css`, per i Core Web Vitals: ogni articolo era un documento di circa 700 KB, 556 dei quali di CSS, che nessuna cache riusava. Bing segnala le pagine così pesanti ("HTML size is too long") e può non leggerne tutto il contenuto. ⚠️ Ciò che l'inline garantiva era il titolo nel primo fotogramma, e con lui l'LCP: con un file esterno il browser può disegnare la pagina prima di aver letto il titolo, e allora Lighthouse stima un LCP di 5 secondi invece di 1,5. Per questo negli articoli `<link rel="expect" href="#tli-article-title" blocking="render">` ([templates/article/index.html.twig](https://github.com/TurboLabIt/TurboLab.it/blob/main/templates/article/index.html.twig)) fa aspettare il primo disegno finché il browser non ha letto il titolo. Lo capisce Chrome, il browser su cui si misurano i Core Web Vitals; gli altri lo ignorano (📚 [MDN: rel="expect"](https://developer.mozilla.org/en-US/docs/Web/HTML/Reference/Attributes/rel#expect)).

Negli elenchi ([templates/archive/index.html.twig](https://github.com/TurboLabIt/TurboLab.it/blob/main/templates/archive/index.html.twig)) l'LCP è la prima immagine, che resta `loading="lazy"` come le altre: caricarla subito, con priorità alta, portava la stima di Lighthouse da 3,76 a 3,91 s in ogni giro.

Misurato con Lighthouse su dev0 (mediane, CSS inline ➡ file): articolo su mobile, LCP 1,56 ➡ 1,52 s e TBT 86 ➡ 19 ms; homepage su mobile, LCP 4,43 ➡ 4,21 s; elenco su mobile, FCP 1,56 ➡ 1,51 s e LCP 3,75 ➡ 3,76; su desktop FCP da 0,40-0,70 a 0,36-0,39 s. CLS invariato. 🛑 Chi cambia come arrivano gli stili lo rimisura così, a turni alternati (skill `tli-lighthouse`). [tests/Smoke/StylesheetTest.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Smoke/StylesheetTest.php) controlla che `app.css` resti un file e che il primo disegno di un articolo aspetti il titolo.


### Player di YouTube in homepage: si carica quando serve

Il player di [templates/home/video-player.html.twig](https://github.com/TurboLabIt/TurboLab.it/blob/main/templates/home/video-player.html.twig) non ha `src`, ma `data-src`: [assets/js/youtube-integration.js](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/js/youtube-integration.js) carica il primo video quando il lettore arriva a meno di 800 px, o subito se sceglie un video dalle miniature, e allora il primo non si carica più. Il player sta da 1,5 schermate (su un monitor da 1920 px) a 6 (su un telefono) sotto la prima, e porta 1,3 MB di file di YouTube che quasi nessuno vedeva. Misurato con Lighthouse su dev0 (mediane, prima ➡ dopo): la homepage scarica 2,1 ➡ 0,8 MB; su mobile TBT 136 ➡ 65 ms e LCP 4,21 ➡ 4,06 s; su desktop FCP 0,62 ➡ 0,37 s. Senza JavaScript resta un link al video.

🛑 Non `loading="lazy"`: il browser caricherebbe il primo video appena il player entra nello schermo, anche sopra quello appena scelto. 🛑 E il JavaScript non imposta mai `src`: anche il primo video si carica con `contentWindow.location.replace()`, perché un indirizzo che entra nella cronologia dell'iframe si ricarica da solo quando il browser la ripristina (nel luglio 2026 un video ripartiva da solo tornando alla pagina). Per lo stesso motivo un video scelto dalle miniature parte con un comando al player (`postMessage`, `playVideo`), mai con `autoplay=1` nell'indirizzo.

Il player mostra il video più recente del canale, Short compresi: scelta voluta. ⚠️ Uno Short può comparire con il suo primo fotogramma invece della copertina: è un test A/B di YouTube (`embeds_enable_shorts_ui`, visto a dicembre 2026 in circa metà dei caricamenti), non un errore nostro, e nessun parametro dell'embed lo evita. Niente immagine nostra sopra il player (lo vietano le regole di YouTube) né avvio da script (non conta come visualizzazione). La via d'uscita, per gli Short nuovi: mettere la copertina nei primi 3 fotogrammi circa, come immagine 16:9 nella fascia centrale, perché di un fotogramma 1080x1920 il player mostra solo i 1080x608 al centro (da y 656 a 1264), con il logo in alto a sinistra, Play al centro e il titolo in basso (dall'80% dell'altezza su desktop, dal 63% su un telefono).

[tests/Smoke/HomeTest.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Smoke/HomeTest.php) controlla che il player non si carichi con la pagina; come si comporta lo dice solo un browser (skill `tli-browser-test`).


### article.css: agganciare al corpo dell'articolo, non al wrapper

Gli stili di `article.css` arrivano anche a pagine che **non** mostrano un articolo: `/scrivi` (`templates/article/editor/new.html.twig`), `/info`, `/statistiche` e `/cerca`. Le prime tre usano il wrapper `.tli-article-main-content` della pagina articolo e ci mettono dentro le loro tabelle, su `/scrivi` e `/info` quelle di Bootstrap (`.table`, `.table-sm`, `thead.table-primary`).

Le regole che stilizzano il contenuto redazionale (tabelle, heading, blocchi di codice, ...) vanno quindi agganciate a `#tli-article-body` — più `.ck.ck-content.ck-editor__editable` quando devono valere anche in editing — e **mai** a `.tli-article-main-content`. Scritto sul wrapper, il CSS delle tabelle degli articoli sovrascrive Bootstrap e rende illeggibili gli elenchi articoli di `/scrivi` (bordo su ogni cella, header grigio al posto di `table-primary`, e `overflow-wrap: anywhere` che spezza "Modificato" in "Mod ifica to").


### Iframe e immagini del corpo: solo i nostri

Nel corpo dell'articolo le regole valgono solo per gli elementi che produciamo noi, perché nel testo può finire anche altro (un annuncio, un'immagine esterna in un corpo storico):

- **iframe**: tutta larghezza e 16:9 solo per YouTube, cioè `src` che inizia per `https://www.youtube-nocookie.com/embed/`, sia in visualizzazione (`HtmlProcessorForDisplay`) sia in editing (plugin `youtube.js`). Un iframe di altro tipo mantiene le sue dimensioni: con la regola su ogni iframe, un annuncio 336x280 diventava largo quanto la colonna e alto 9/16.
- **zoom** (`js/zoom-images.js`): cursore `zoom-in` sulle immagini in `/immagini/` e lightbox solo per quelle presenti nella sua galleria. Il clic su qualunque altra immagine resta un clic normale: prima il gestore lo annullava sempre, e un'immagine fuori dalla galleria apriva la prima foto.


### Peso del testo: il 400 di Bootstrap, non il 300 del tema

Il tema metteva `font-weight: 300` sul `body` di [assets/styles/newspark/style.css](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/styles/newspark/style.css): tolto, il testo prende il 400 di Bootstrap. Con 300, tutto il testo che eredita il peso del `body` (footer, estratti degli elenchi, metadati, risultati di ricerca, testo nell'editor...) era sottile dove il font di sistema ha una variante light (Segoe UI su Windows, SF su macOS e iOS, Roboto su Android), e uno `<strong>` non era in grassetto: per Bootstrap è `bolder`, che partendo da 300 vale 400. Il testo degli articoli era già a 400 (`.post-text` del tema), quello nell'editor no: chi scriveva vedeva il testo più sottile di chi legge.

⚠️ Un peso relativo (`bolder`, `lighter`) cambia con quello del `body`: la barra in alto (`#tli-userbar-load-target` in [assets/styles/userbar.css](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/styles/userbar.css)) aveva `bolder`, che sul 300 dava 400; sul 400 avrebbe messo in grassetto tutta la barra, e i due inviti (Esegui login, Iscriviti ora) non si sarebbero più distinti. Tolto, la barra resta com'era.

⚠️ Sui server di sviluppo il browser headless mostra il sito in DejaVu Sans, che non ha una variante light: lì 300 e 400 sembrano uguali (come vedere la differenza: skill [tli-browser-test](https://github.com/TurboLabIt/TurboLab.it/tree/main/.claude/skills/tli-browser-test)).


### Parole più lunghe della riga: vanno a capo, non allargano la pagina

Diversi titoli contengono una parola più lunga della riga: un codice d'errore (`MOZILLA_PKIX_ERROR_OCSP_RESPONSE_FOR_CERT_MISSING`, `KMODE_EXCEPTION_NOT_HANDLED`), il nome di un file o di un componente (`Windows.SecurityCenter.SecurityAppBroker`). Il trattino basso e il punto non sono punti in cui andare a capo, quindi su un telefono il titolo di un articolo così allargava la pagina fino a 1253 px invece di 390, e su desktop usciva dalla sua colonna finendo sopra quella laterale. Lo stesso succedeva alle card degli elenchi e al testo degli articoli (un link, un `<strong>`).

Per questo [assets/styles/app.css](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/styles/app.css) mette `overflow-wrap: break-word` su `body`: una parola si spezza solo quando da sola non sta nella riga, quindi il resto del testo non cambia. Non `anywhere`, che cambia anche la larghezza minima del contenuto: nelle tabelle spezza parole che ci starebbero (vedi sopra, `/scrivi`).

`break-word` non basta a un elemento flex accanto a una miniatura: la sua larghezza minima resta quella della parola più lunga, e la riga esce lo stesso. Per questo `.gallery_item_content` (liste della homepage e del footer, in `app.css`) e il titolo dei video in homepage (`.tli-video-thumb > .flex-grow-1`, in [assets/styles/youtube-integration.css](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/styles/youtube-integration.css)) hanno `min-width: 0`. Un nuovo layout flex con un titolo accanto a un'immagine ha bisogno della stessa regola.

Resta un'eccezione, accettata per scelta: a 320 px la homepage e gli elenchi sono larghi 322, perché la barra dei numeri di pagina ha bisogno di 334 px. Da 334 px in su ogni pagina deve starci esattamente.


### /scarica/da-controllare e /immagini/orfane: card, tabelle impilate sotto i 992 px

Le due pagine di controllo per gli autori hanno un foglio di stile loro, l'entry `checks` ([assets/styles/checks.css](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/styles/checks.css)), che solo i loro due template caricano con `inline_css()`: ogni controllo è una card (`.tli-check`) con il numero dei risultati in un badge, e un controllo senza risultati è una riga in una card verde (`.tli-check-passed`), in fondo su `/scarica/da-controllare`, al posto della griglia su `/immagini/orfane`.

Le tabelle restano tabelle da 992 px in su. Sotto, ogni riga diventa un blocco: l'intestazione sparisce e ogni cella mostra sopra di sé l'etichetta del suo `data-label`. Il motivo sono i nomi di file senza spazi (`Disattiva_Windows_Defender_in_Windows_10_Aprile_2018_Update`): una colonna non può essere più stretta della sua parola più lunga, quindi su un telefono la pagina era larga 657 px invece di 390, e a 768 px la colonna del titolo scendeva a una parola per riga. `overflow-wrap: anywhere` sulle celle non risolve: abbassa la larghezza minima di tutte le colonne, e il browser spezza i nomi anche su desktop, dove ci starebbero interi. Un nome più largo della tabella intera scorre dentro il suo `.table-responsive`, senza allargare la pagina.

⚠️ La skill [tli-unlinked-downloads](https://github.com/TurboLabIt/TurboLab.it/tree/main/.claude/skills/tli-unlinked-downloads) legge l'HTML di `/scarica/da-controllare` (il titolo della card, il badge con il numero, la `<section>`, le celle): chi lo cambia aggiorna anche il suo script.

Le immagini orfane sono una griglia (`.tli-check-images`): 4 colonne da 992 px in su, 3 da 576, 2 sui telefoni, ognuna con il titolo, l'ID, chi l'ha caricata e la data di cancellazione, in rosso nell'ultimo mese. Il nome di chi l'ha caricata porta alla sua pagina autore: è nero sul grigio della riga, come i link nelle *strip* dei metadati, perché il blu del sito sul grigio non arriva al contrasto di 3:1 che un link deve avere col testo intorno. La miniatura sta intera in un riquadro 4:3 (`object-fit: contain`): ritagliata come nelle card degli articoli, una schermata di telefono o una finestra lunga non si riconoscerebbe. È la misura `reg`, non `max`: la pagina carica tutte le orfane, e a 1920 px ognuna peserebbe troppo. ⚠️ L'`aspect-ratio` non è solo estetica: riserva l'altezza del riquadro prima che l'immagine (`loading="lazy"`) arrivi, e senza la griglia si sposterebbe a ogni caricamento.


### /info: tre tabelle con la stessa prima colonna, link in blu

Le tre tabelle di `/info` (Applicazione, Stack tecnologico, Hardware: [templates/info/server-info.html.twig](https://github.com/TurboLabIt/TurboLab.it/blob/main/templates/info/server-info.html.twig)) portano la classe `.tli-server-info`, con due regole in [assets/styles/app.css](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/styles/app.css):

- la prima colonna è il 35% della tabella, in tutte e tre. Il commit, nella prima, ha un messaggio di 200 caratteri, e con la larghezza automatica il browser restringeva le etichette di quella tabella fino a mandarle a capo, mentre nelle altre due stavano su una riga: le colonne non erano allineate. Al 35% anche "Versione sito (git commit)" sta su una riga su desktop;
- i link sono `#0a6cc9`, come nelle card di `/scarica/da-controllare`. Il tema colora ogni `a` di `#17222B`, quasi il nero delle celle, e il link al commit su GitHub e "Rimosso" sembravano testo. Il blu ha un contrasto di 4:1 col nero intorno e di 5,25:1 sul bianco.


### Editor: un articolo modificato altrove si ricarica da solo, e non si sovrascrive per sbaglio

Con la pagina aperta nell'editor, lo stesso articolo può cambiare altrove: in un'altra scheda, da un coautore, da uno script, direttamente nel database. Salvare il testo vecchio cancellerebbe quelle modifiche, e il sito non tiene le versioni precedenti. Le difese sono due, basate sulla stessa impronta di titolo e corpo salvati ([Article::getContentRevision()](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/Cms/Article.php)), che chi può modificare l'articolo riceve con la pagina (`data-revision`):

1. **La pagina se ne accorge** ([assets/js/article-edit-freshness.js](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/js/article-edit-freshness.js)): chiede l'impronta al server ogni 20 secondi, solo finché la scheda è visibile, e subito quando l'autore torna sulla pagina. Se è cambiata e non c'è nulla da salvare, la pagina si ricarica e lo dice (`Articolo ricaricato: era stato modificato altrove`); se ci sono modifiche non salvate resta com'è, e la barra in basso fa scegliere tra `Ricarica` e `Salva lo stesso`
2. **Il server rifiuta il salvataggio** ([ArticleEditorController::update()](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Controller/Editor/ArticleEditorController.php)): ogni salvataggio manda l'impronta del testo da cui è partito. Se nel database ce n'è un'altra, la risposta è 412 e non viene scritto nulla. Senza impronta (`Salva lo stesso`, o uno script) si salva comunque

- L'impronta non è `updated_at`: una query può lasciarlo com'è, e la sincronizzazione del topic dei commenti lo sposta dopo un normale salvataggio, quindi la pagina si ricaricherebbe per niente
- Solo il salvataggio risponde con la nuova impronta. Se lo facesse anche un cambio di tag o di stato, la pagina prenderebbe per suo un testo che non ha mai mostrato
- "Non salvato" si decide su `editor.getData()`, non sull'HTML dell'editor: lì un clic su un link o su un'immagine aggiunge una classe, e sembrerebbe una modifica
- I salvataggi partono uno alla volta: un Ctrl+S dato mentre il precedente è in corso aspetta. Annullare il primo dal browser non impedisce al server di scriverlo, e il secondo, con l'impronta di prima, verrebbe rifiutato
- Si salva solo a mano (Ctrl+S o il pulsante), mai a tempo. Finché un'immagine incollata o trascinata nel testo è ancora in caricamento il salvataggio è rifiutato ([data-uri-upload.js](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/js/ckeditor-plugins/data-uri-upload.js)): nel database finirebbe l'intera immagine in base64
- La ricarica aspetta finché c'è una finestra modale aperta, un caricamento in corso o un campo in uso. Dopo un 403 (login scaduto) o un 404 la pagina smette di chiedere, finché l'autore non ci torna sopra
- ⚠️ Il campo del titolo ha `autocomplete="off"`: senza, dopo una ricarica Firefox rimette nel campo il titolo di prima, e il salvataggio successivo lo riscriverebbe nel database


### Data di pubblicazione: per gli amministratori si apre in un selettore a 24 ore

Agli amministratori, nella *strip* sotto il titolo di un articolo pubblicato, la data è un pulsante ([templates/article/editor/published-at-picker.html.twig](https://github.com/TurboLabIt/TurboLab.it/blob/main/templates/article/editor/published-at-picker.html.twig)): lo stesso testo che vedono tutti, `#17222B` come i link della strip e con una matita, che al clic lascia il posto al selettore (giorno, ora, minuti, "Adesso", "Salva" e ✕; "Adesso" mette l'ora corrente di Roma, qualunque sia il fuso del browser, lasciando il giorno com'è e senza salvarla), gestito da [assets/js/article-edit-publishable.js](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/js/article-edit-publishable.js), con gli stili in [assets/styles/article-edit.css](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/styles/article-edit.css).

- Non è un `<input type="datetime-local">`: quello mostra l'ora come la lingua del browser (AM/PM in un browser inglese), e la sua lista delle ore parte dalle 00. Ora e minuti sono due `<select>`, sempre a 24 ore, con le ore dalle 08 alle 23 e poi dalle 00 alle 07. Il giorno resta un `<input type="date">`, col calendario del browser, che però lo scrive nel formato della sua lingua (in un browser inglese, prima il mese). Lo script ricompone giorno, ora e minuti nel formato che l'endpoint legge.
- ⚠️ Il `display: inline-flex` del form sta in article-edit.css, non nella classe `d-inline-flex`: le utility di Bootstrap sono `!important` come `[hidden] { display: none !important }` del suo reboot, e venendo dopo vincono, quindi il form chiuso resterebbe visibile.


### Calendario: gli amministratori spostano gli articoli trascinandoli

In [/calendario](https://turbolab.it/calendario) un amministratore trascina un articolo su un altro giorno (su un telefono, tenendolo premuto per un secondo) e ne cambia così la data di pubblicazione: [assets/calendar.js](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/calendar.js) la salva con lo stesso endpoint del selettore qui sopra. Il giorno cambia, l'ora resta. La conferma compare solo se la data di partenza o quella di arrivo, ora compresa, è già passata a Roma, qualunque sia il fuso del browser: riordinare gli articoli che devono ancora uscire non chiede nulla. Una guida in programma a mezzanotte la chiede quindi anche quando la si sposta a oggi. Se il server rifiuta o non risponde, l'articolo torna dov'era, con il motivo.

- Chi può spostare lo dice la pagina, non gli eventi: `/calendario/eventi` salta il login (`AUTH_IGNORED_ROUTES`) ed è uguale per tutti. Solo agli amministratori ([ArticleSentinel::canMoveOnCalendar()](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/Sentinel/ArticleSentinel.php)) la pagina dà `data-set-published-at-url`, e senza quell'indirizzo lo script non rende trascinabile nulla
- Per tutti gli altri il calendario finisce con il giorno dell'ultimo articolo (`data-max-date`), o dell'ultimo video programmato se viene dopo ([vedi youtube.md](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/youtube.md)); per gli amministratori non finisce, altrimenti l'ultimo articolo in programma non si potrebbe spostare più avanti
- Dopo ogni salvataggio, riuscito o no, il calendario ricarica gli eventi: quello che si vede è quello che c'è nel database
- Il titolo di un evento occupa al massimo due righe, poi finisce con "…" (`-webkit-line-clamp`); quello intero compare al passaggio del mouse, nel tooltip del browser. Mostrarlo tutto, su quante righe servono, rendeva il mese alto il doppio e confuso. Sotto i 768 px resta su una riga sola: un giorno è largo una cinquantina di pixel, e due righe basterebbero appena per l'icona e l'ora
- Il calendario è alto quanto i suoi eventi (`height: 'auto'`): di suo FullCalendar mantiene le proporzioni, e un mese pieno scorrerebbe dentro il riquadro
- Ogni evento ha un'icona al posto del pallino di FullCalendar, la stessa che il sito usa altrove: il giornale verde per le news, il libro blu per gli articoli, il logo di YouTube o di YouTube Shorts per i video. Il server dà la classe (`className`), [assets/styles/calendar.css](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/styles/calendar.css) l'icona


### Menu dell'editor con scelte lunghe: vanno a capo sui telefoni e si aprono dove c'è posto

Le scelte dei menu "Uso AI" e "Stato di pubblicazione" ([ai-badge.js](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/js/ckeditor-plugins/ai-badge.js), [publishing-status.js](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/js/ckeditor-plugins/publishing-status.js)) arrivano a una sessantina di caratteri. CKEditor limita il pannello di un menu al 75% della finestra (`max-width: 75vw`) e il suo reset (`.ck-reset_all`) mette `white-space: nowrap` a tutta la sua interfaccia: su un telefono da 390 px le scelte uscivano dal pannello e dallo schermo, e la pagina si allargava (426 px con "Uso AI", 578 con il menu di stato di un amministratore, 502 con quello di un autore). Entrambi i menu passano da `fitLongChoices()` ([assets/js/article-edit-dropdown.js](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/js/article-edit-dropdown.js)), che dà loro la classe `.tli-dropdown-long-labels`, con le sue regole in [assets/styles/article-edit-ckeditor.css](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/styles/article-edit-ckeditor.css):

- il pannello è largo quanto il testo (`width: max-content`), sempre entro il 75%: senza, un pannello in posizione assoluta si misura sul pulsante che lo apre, e su un telefono restava di 197 px;
- le etichette vanno a capo, e solo dove non c'è posto: su tablet e desktop restano su una riga;
- i pulsanti tornano `flex` (la regola comune a tutti i menu li fa `block`, e nel menu "Uso AI" la seconda riga finirebbe sotto la spunta), e la casella della spunta non si restringe: vuota, si azzerava, e le due scelte non erano più allineate.

⚠️ Andare a capo non basta: il pannello deve anche aprirsi dal lato del pulsante dove ci sta. CKEditor sceglie il lato misurando la finestra (`window.innerWidth`), ma su un telefono la finestra si allarga con qualunque cosa esca dallo schermo, compreso il pannello che sta posizionando, misurato dove si era aperto l'ultima volta (all'inizio, verso destra): il lato che sbordava sembrava starci, e a 360, 375 e 412 px "Uso AI" si apriva oltre il bordo e allargava la pagina. Per questo `fitLongChoices()` dà a CKEditor un limite (`panelPositionLimiter`): lo schermo come lo vede la pagina, cioè `clientWidth` e `clientHeight` di `<html>`, che nessun pannello allarga. Non l'elemento `<html>` in sé: Newspark gli dà `height: 100%`, quindi è alto uno schermo, e con la pagina scorsa più in basso è fuori vista e CKEditor lo ignora.


### Pulsante `Verifica`: segnala all'autore, non blocca mai

Il pulsante con il microscopio cerca nell'articolo **salvato** le sviste da correggere prima di pubblicare ([ArticleAdvisor](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/Cms/ArticleAdvisor.php)) e le elenca in una finestra, ognuna con un pezzo di testo per ritrovarla. Sono consigli: l'articolo si salva e si pubblica comunque. Con modifiche non salvate non parte, e chiede di salvarle prima.

Per ora cerca:

- i riferimenti a `docs.google.com/document/` rimasti dalla bozza
- il formato `UPD` (`<ins>`, il riquadro verde) usato come evidenziatore. Serve a segnalare le novità aggiunte dopo la pubblicazione, quindi in un articolo nuovo non ha niente da segnalare

⚠️ Il secondo controllo riguarda solo gli articoli nuovi (`ArticleAdvisor::isNew()`), e tace se il titolo comincia con `[Upd: …]` o se il riquadro si presenta come un aggiornamento (`Trattazione aggiornata a…`). Su un articolo già uscito non si può decidere dal testo: molti aggiornamenti veri non dicono di esserlo (`La versione gratuita non è più disponibile`). La sola data di pubblicazione mancante non basta a dire che un articolo è nuovo, perché `ArticlePlanner` toglie quella passata a ogni cambio di stato: per questo conta anche la data di creazione.

La stessa verifica parte da sola dopo ogni cambio di stato di pubblicazione, tranne `Bloccato/rimosso`. In quel caso la finestra si apre solo se c'è qualcosa da segnalare, o se la richiesta è fallita: un controllo mai avvenuto non deve sembrare un articolo a posto. Chi preme il pulsante riceve invece sempre una risposta, anche `Tutto a posto!` ([article-edit-advise.js](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/js/article-edit-advise.js)).


### Tablet in verticale: la pagina usa tutta la larghezza

Tra 576 e 991 px il `.container` di Bootstrap ha una larghezza fissa: 540 px, poi 720 da 768 in su. Su un tablet largo 720 px la pagina era una colonna con 90 px vuoti per lato, e a 991 px ne avanzavano 135. Per questo, solo in quella fascia, [assets/styles/app.css](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/styles/app.css) gli dà `max-width: 100%`: restano i 12 px di margine per lato dei telefoni. Da 992 px in su, dove arriva la colonna laterale, le larghezze sono quelle di Bootstrap.

⚠️ Una card larga quanto un tablet non può tenere l'immagine alta 250 px: a 696 px di larghezza le copertine perdevano la testa delle persone e la prima riga del titolo. Nella stessa fascia `.tli-uniform-slider-image` ([assets/styles/mosaic-and-slider.css](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/styles/mosaic-and-slider.css), homepage ed elenchi) segue quindi la larghezza, in proporzione 2:1 (348 px a 720), mai sotto i 250 px: le card affiancate, più strette, restano come prima.

Tra 576 e 767 px le card restano una per riga. Affiancate accorcerebbero la pagina, mentre sotto i 712 px la coppia di annunci è ancora impilata: negli elenchi brevi gli annunci supererebbero il 30% dell'altezza ([vedi sotto](#coppia-di-annunci-336x280-fine-articolo-homepage-ed-elenchi)).


### Logo: 360 px, sui telefoni stretti si restringe in proporzione

Il logo dell'intestazione e quello del footer (`.logo img`, `.footer-logo img` in [assets/styles/app.css](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/styles/app.css)) sono larghi 360 px e alti 62, con `all: revert`: toglie la regola del tema `img { max-width: 100% }`, che con l'altezza fissa schiacciava il logo quando la colonna era più stretta (con lo zoom del browser). Sotto i 576 px, però, la colonna è larga quanto lo schermo meno 24 px, e su un telefono più stretto di 384 px il logo ne usciva: a 360 px, una larghezza comune su Android, ogni pagina del sito era larga 373 px e scorreva di lato.

Per questo, solo sotto i 576 px, il logo ha `max-width: 100%` con `height: auto` e `aspect-ratio: 360 / 62`, e si restringe in proporzione: 296 px a 320, 336 a 360, 351 a 375; da 390 in su resta di 360. ⚠️ `aspect-ratio` sembra superfluo, visto che l'`<img>` ha gli attributi `width` e `height`, ma `all: revert` scarta anche quelli: senza, il logo è alto 0 px finché l'immagine non arriva, e quando arriva sposta la pagina.

Sopra i 576 px resta di 360 px anche dove la sua colonna è più stretta (l'intestazione tra 992 e 1199 px, larga 296; il footer tra 768 e 991, larga da 296 a 389): accanto non c'è niente e il logo non esce dallo schermo, mentre restringerlo lì lo cambierebbe su schermi comuni, come i 1024 px di un tablet in orizzontale.

Il forum ha un logo suo ([assets/styles/forum/logo.css](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/styles/forum/logo.css)): un'immagine di sfondo larga 340 px (`.site_logo`) dentro il link `.logo`, che sui telefoni è un `inline-block` con 10 px di padding per lato. Il `max-width: 100%` di `.site_logo` non basta, perché il link prende la larghezza proprio dal logo: largo 360 px, allargava ogni pagina del forum (366 px a 360). Per questo anche il link ha `max-width: 100%`, con `box-sizing: border-box` (senza, il padding resterebbe fuori dal 100%), e il logo cambia solo sotto i 370 px: 290 px a 320, 330 a 360.


### Icone del footer: 32 px sotto i 576 px, per stare su una riga

Sotto il logo del footer ci sono le icone di `Seguici` ([FrontendHelper::getFollowUsLinks()](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/FrontendHelper.php)): i quadrati di 40 px del tema, in `inline-block`, separati dallo spazio tra un `<li>` e l'altro (4-5 px, secondo il font). Con la nona icona (Google, dicembre 2026) la riga non bastava più ai telefoni: a 390 e 412 px l'ultima andava a capo da sola. Per questo, solo sotto i 576 px, i quadrati sono di 32 px e l'icona si riduce in proporzione (`font-size: 0.8em`, in [assets/styles/app.css](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/styles/app.css)): nove stanno su una riga da 360 px in su, a 320 vanno su due (8 + 1). ⚠️ La misura è fatta su nove icone: con una decima, a 360 px si torna a capo. Tra 768 e 991 px la colonna del footer è larga da 296 a 389 px, e le icone stanno comunque su due righe.


### Sticky 300x600: ultimo della colonna laterale, con il markup che Clickio si aspetta

Sul sito gli annunci sono di Clickio, sul forum di AdSense. [templates/base.html.twig](https://github.com/TurboLabIt/TurboLab.it/blob/main/templates/base.html.twig) carica su ogni pagina il consenso, il codice comune e i due sticky in basso (728x90 per i desktop, 320x100 per i telefoni): quale mostrare lo decide Clickio secondo il dispositivo.

Il terzo sticky, 300x600 ([templates/ads/clickio/sticky-sidebar.html.twig](https://github.com/TurboLabIt/TurboLab.it/blob/main/templates/ads/clickio/sticky-sidebar.html.twig)), è solo negli articoli, per chi legge. È l'ultimo elemento della colonna laterale ([templates/parts/column-articles.html.twig](https://github.com/TurboLabIt/TurboLab.it/blob/main/templates/parts/column-articles.html.twig)) e resta fermo sullo schermo mentre l'articolo scorre, quindi nella colonna niente può venire dopo di lui. Gli articoli sopra sono al massimo 3 (`ArticleCollection::SIDEBAR_MAX_ARTICLES`), così ci si arriva prima. `/info` usa la stessa colonna senza annunci (`hasAds: false`): è troppo corta.

La configurazione dell'annuncio è di Clickio, la stessa di TLI1, e resta com'è: è il nostro markup che le si adegua, per scelta. Indica i confini dello sticky con due selettori CSS:

- comincia sotto `ul.sidebar_list>li.widget.widget-sidebar:nth-last-of-type(1)` (`s_s_top`): per questo la colonna è una `ul.sidebar_list` di `li.widget.widget-sidebar`
- si ferma sopra il primo `footer` della pagina (`s_s_bot`): per questo la biografia dell'autore e i link agli articoli precedente e successivo sono il `<footer>` dell'articolo. Con il solo footer del sito, l'annuncio passerebbe sopra i commenti, che sono a tutta larghezza

⚠️ Se uno dei due selettori non trova nulla, l'annuncio non compare e nessun errore lo dice. [tests/Smoke/ArticleSidebarAdTest.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Smoke/ArticleSidebarAdTest.php) controlla entrambi. Dove tra i due non c'è abbastanza spazio (articoli molto corti) l'annuncio resta al suo posto senza seguire lo scorrimento; in quelli lunghi se ne alternano fino a 10 lungo la colonna (`s_lmt`), ognuno fermo per circa una schermata (`s_d_trvl`).

In homepage non c'è un posto per lui: in fondo alle sue colonne avrebbe poche decine di pixel in cui muoversi, o nessuno, e il primo `footer` è quello del sito, quindi coprirebbe le sezioni a tutta larghezza.

La configurazione in uso si legge nello script di Clickio che ogni pagina carica (`device` è `[desktop, tablet, mobile]`). 🛑 Mai caricando gli annunci in un browser headless: conterebbero come visualizzazioni finte. ⚠️ L'ID di un annuncio nel pannello di Clickio non è quello nel codice.

🛑 Due posizioni valutate e scartate, per scelta: sopra il testo (lo spinge fuori dalla prima schermata) e l'inserimento automatico di Clickio dentro il testo (fino a 20 annunci per articolo).


### Coppia di annunci 336x280: fine articolo, homepage ed elenchi

I due annunci prima dei tag ([templates/ads/clickio/square-pair.html.twig](https://github.com/TurboLabIt/TurboLab.it/blob/main/templates/ads/clickio/square-pair.html.twig)) stanno fianco a fianco quando c'è posto e si impilano altrimenti (flex con `flex-wrap` di Bootstrap). Affiancati servono 688 px (2 × 336 più 16 di spazio), ma tra 1200 e 1399 px la colonna del testo è larga 676 px: per questo `.tli-ad-pair` ([assets/styles/article.css](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/styles/article.css)) si allarga sui 30 px di padding laterale del riquadro dell'articolo (`.post-layout-top-content-3` del tema), come fa Newspark stesso con `.post-layout-top-content-2`. Solo da 576 px in su: sotto, il tema porta il padding a 15 px, e un margine di -30 px farebbe scorrere la pagina di lato.

Risultato: affiancati da 1200 px in su e tra 712 e 991 px (articolo a tutta larghezza), impilati tra 992 e 1199 px e sotto i 712.

Ognuno sta al centro della sua metà della riga: ogni posto (`.tli-ad-pair > div` in [assets/styles/ads.css](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/styles/ads.css), globale perché la coppia è negli articoli, in homepage e negli elenchi) parte da 336 px e cresce quanto l'altro, e centra il contenitore che Clickio ci inserisce. Base di 336 px, non 0: con 0 i due posti starebbero sempre sulla stessa riga e non si impilerebbero mai; e nemmeno `auto`, che con un solo annuncio arrivato darebbe due metà diverse. In homepage le metà cadono così sotto le due colonne di card. Lo stesso annuncio può ripetersi perché Clickio ne dà uno a ogni `<script>` che contiene il suo codice (`['b']['_601521']`): ogni copia deve averlo scritto per intero.

In homepage la stessa coppia segue tutte e quattro le card dello slider in alto, prima del mosaico ([templates/home/index.html.twig](https://github.com/TurboLabIt/TurboLab.it/blob/main/templates/home/index.html.twig)). Lì sta sotto la prima schermata a tutte le risoluzioni comuni (comincia a 1229 px dall'alto a 1366, a 1157 px da 1536 in su): non spinge giù le notizie, e il suo arrivo in ritardo non sposta nulla di visibile al caricamento. Tra le due righe di card sarebbe entrata nella prima schermata di un monitor 1920x1080. La colonna principale è abbastanza larga senza allargarsi sul padding (736 px tra 1200 e 1399, 856 da 1400, da 688 in su tra 712 e 991; `article.css` in homepage non c'è), quindi affiancati e impilati nelle stesse fasce dell'articolo. La colonna di destra finisce prima di quella principale: a 1366 lo spazio vuoto sotto di lei passa da circa 690 a circa 990 px.

Negli elenchi di articoli ([templates/archive/index.html.twig](https://github.com/TurboLabIt/TurboLab.it/blob/main/templates/archive/index.html.twig): tag, news, pagine successive della homepage, autori, viste) la griglia procede a cicli di dieci card (due grandi, due righe da tre, due grandi), e la coppia occupa una riga intera (`col-12`), due volte per pagina al massimo, dopo le prime due righe: dopo le due card grandi (la 2ª card) e dopo la prima riga da tre (la 5ª). Tutte e due in cima per scelta di Zane, pur sapendo che la prima entra nella prima schermata a 1920x1080 (da 912 px, su circa 970 visibili) e su un tablet verticale 820x1180 (da 900-960 px, su circa 1100), dove gli annunci che arrivano in ritardo spostano in vista la seconda riga di card. Alle altre risoluzioni comuni la prima comincia sotto la prima schermata: tra 912 e 1156 px dall'alto su desktop e tablet, tra 1500 e 2000 px circa sui telefoni. La seconda comincia tra 1770 e 2240 px su desktop e tablet, oltre i 3700 sui telefoni: sui desktop le separa una sola riga di card, circa 630 px, quindi scorrendo se ne vedono parti di tutte e due insieme. Il contenitore a tutta larghezza basta sempre (1296 px da 1400, 1116 tra 1200 e 1399, 936 tra 992 e 1199, da 688 in su tra 712 e 991): affiancati da 712 px in su, impilati sotto.

Le misure in homepage e negli elenchi sono di novembre 2026. A dicembre le voci del menu sono diventate più basse (sotto, [StellarNav](#stellarnav)): da 992 px in su le coppie cominciano circa 20 px più in alto dove il menu sta su una riga, circa 40 dove va a capo; sui telefoni non cambia nulla. Sui tablet in verticale, che da dicembre usano [tutta la larghezza](#tablet-in-verticale-la-pagina-usa-tutta-la-larghezza), negli elenchi la prima coppia comincia tra 870 e 990 px dall'alto e la seconda tra 1570 e 1710; tra 576 e 767 px, dove le card sono una per riga, a circa 1500 e oltre i 3200. In homepage comincia oltre i 2000 px in tutta la fascia.

Ogni coppia compare solo se dopo di lei restano almeno due card (`loop.revindex0 >= 2`), per via di uno dei Better Ads Standards: con annunci oltre il 30% dell'altezza della pagina mobile, Chrome può bloccare gli annunci dell'intero sito. Su un telefono, contando lo sticky in basso, un elenco di due card chiuso dalla coppia è per il 37% annunci, uno di tre per il 30%, uno di quattro tra il 22 e il 26%. Per lo stesso motivo non è più fitta di così: su un telefono ogni coppia è un blocco di quasi 600 px.


### Chi non vede gli annunci: lo staff, tranne dove la cache è di tutti

I template degli annunci ([templates/ads/clickio/](https://github.com/TurboLabIt/TurboLab.it/tree/main/templates/ads/clickio)) li mostrano a meno che la pagina non passi `hasAds` falso: una pagina che non lo passa ha gli annunci. Non li ha:

- lo staff (gli editor), sulle pagine costruite per chi le guarda, cioè senza cache o in cache solo per chi non ha fatto login (`isCachable(true)`): pagine autore, `/info`, `/statistiche`, ricerca, calendario, `/scrivi`, `/scarica/da-controllare` e `/immagini/orfane` passano [BaseController::hasAdsForCurrentUser()](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Controller/BaseController.php);
- in un articolo, chi lo può modificare (lo staff e gli autori dell'articolo), e nessuno se l'articolo ha `show_ads` a 0 ([ArticleController](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Controller/ArticleController.php));
- nessuno, nelle pagine di iscrizione e disiscrizione della newsletter.

`show_ads` viene da TLI1 e non ha un'interfaccia: si imposta a mano nel database. È a 0 su una decina di articoli, compreso quello dei test, quindi un test sugli annunci prende il suo articolo da `BaseT::getArticleWithAds()`.

Su homepage, `/news`, tag e viste lo staff li vede: lì la cache delle viste dà la stessa copia a tutti, anche a chi ha fatto login, quindi la scelta la farebbe chi l'ha costruita, e una visita dello staff subito dopo una pubblicazione (che svuota quelle cache) lascerebbe la pagina senza annunci per tutti. La stessa regola era stata messa in homepage a maggio 2026, e tolta due giorni dopo proprio per questo. In dev e in test la cache è spenta, quindi lì l'errore non si vedrebbe: [tests/Smoke/StaffNoAdsTest.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Smoke/StaffNoAdsTest.php) controlla anche che su queste pagine lo staff abbia ancora gli annunci.


### Colonna laterale: le immagini arrivano con la loro misura

Le immagini della colonna laterale degli articoli e di `/info` ([templates/parts/column-articles.html.twig](https://github.com/TurboLabIt/TurboLab.it/blob/main/templates/parts/column-articles.html.twig)) hanno `width` e `height`: quelle della versione `reg` dell'immagine, calcolate dall'originale senza costruirla ([Image::getBuildDimensions()](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/Cms/Image.php)). [assets/styles/article.css](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/styles/article.css) dà loro `height: auto`, così l'altezza segue la larghezza della colonna, nelle proporzioni giuste: senza, varrebbe l'attributo `height`. Prima la card restava senza immagine finché questa non arrivava, poi cresceva e spingeva giù le altre: su desktop, CLS 0,03-0,06 su ogni pagina di articolo.

In homepage e negli elenchi il problema non c'è: lì l'altezza delle immagini la decide il CSS, 250 px o in proporzione alla larghezza [sui tablet](#tablet-in-verticale-la-pagina-usa-tutta-la-larghezza) (`.tli-uniform-slider-image` in [assets/styles/mosaic-and-slider.css](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/styles/mosaic-and-slider.css)), un file che la pagina dell'articolo non carica, ed è per questo che nella colonna le immagini restano nelle loro proporzioni. [tests/Smoke/LayoutShiftGuardTest.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Smoke/LayoutShiftGuardTest.php) controlla che la misura scritta nella pagina sia quella dell'immagine servita.


### Avviso a chi blocca gli annunci: una barra fissa in basso, che non sposta la pagina

Chi blocca gli annunci vede una sola barra, fissata in fondo allo schermo al posto dello sticky che l'ad-blocker ha tolto ([templates/ads/handstop.html.twig](https://github.com/TurboLabIt/TurboLab.it/blob/main/templates/ads/handstop.html.twig)): il testo è quello dell'avviso di sempre, in tre paragrafi (le eccezioni, con il link al 3557; la donazione; la promessa che il sito resta usabile comunque), con le due mani ai lati (una sola sui telefoni), e il pulsante «Nascondi avviso per 3 giorni» la toglie da ogni pagina per tre giorni (cookie `tli-economics-2025`). La fa comparire [assets/js/economics.js](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/js/economics.js), 7 secondi dopo il caricamento, solo se la pagina aspetta annunci (`window.tliExpectAxx`, scritto dal codice degli annunci), se non c'è la finestra del consenso e se nel frattempo non è arrivato nessun annuncio, né di Clickio né di AdSense. Una pagina senza annunci (`hasAds` falso) non ha nemmeno la barra.

È la stessa sul sito, in fondo a [templates/base.html.twig](https://github.com/TurboLabIt/TurboLab.it/blob/main/templates/base.html.twig), e sul forum, nell'evento `overall_footer_content_after` ([templates/forum/90-overall-footer.html.twig](https://github.com/TurboLabIt/TurboLab.it/blob/main/templates/forum/90-overall-footer.html.twig)). Lo stile ([assets/styles/handstop.css](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/styles/handstop.css)) è importato da tutti e due e fissa il font e `display: inline` sui link: il CSS del forum rende i link `inline-block` e ingrandisce il testo dei paragrafi, e la barra andava a capo a ogni link. Alta 164 px su desktop (il 21% dello schermo a 1366x768, il 15% a 1920x1080), 186 su un tablet a 768 px, 238 su un telefono a 390 e 412 px (28% e 26%), 259 a 360 (33%). Il testo intero è una scelta di Zane (dicembre 2026), dopo aver visto una versione corta di una riga, alta 114 px sui telefoni e 65 su desktop: si notava troppo poco.

Fino a dicembre 2026 l'avviso stava nella pagina, uno per annuncio: tra l'header e il contenuto, prima della coppia di 336x280, nella colonna laterale, in cima al forum e dopo il primo post di un topic. Compariva senza spazio riservato e spostava in basso tutto quello che c'era sotto, a chi era ancora in cima alla pagina: misurato su dev0 con gli annunci bloccati, CLS 0,33 su un telefono e 0,48 sul forum, 0,09-0,12 su desktop. ⚠️ Fissa, la barra non sposta niente quando compare: deve restare `position: fixed`, e quello che arriva dopo il caricamento non va messo nel flusso della pagina senza riservargli lo spazio. 🛑 Nemmeno un lightbox, che il CLS lo eviterebbe: un riquadro che copre la pagina mentre si legge è un interstitial intrusivo, e Google chiede banner che occupino una piccola parte dello schermo (📚 [Avoid intrusive interstitials and dialogs](https://developers.google.com/search/docs/appearance/avoid-intrusive-interstitials)).

[tests/Smoke/AdBlockerBarTest.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Smoke/AdBlockerBarTest.php) controlla che ce ne sia una sola, dopo il footer, sul sito e sul forum, e che il suo stile resti fisso in basso.


### Evidenziazione del codice (highlight.js)

I blocchi `<pre><code class="language-*">` degli articoli sono evidenziati client-side da highlight.js, inserito nell'entry `article`: core + sole lingue di `HtmlProcessorForStorage::ALLOWED_CODE_LANGUAGES`, mai autodetection — un blocco senza classe resta com'è. Il modulo è `js/article-code-highlight.js`; il tema (`github.css`) porta solo i colori dei token, perché sfondo e padding del blocco restano quelli di `article.css` (specificità maggiore). In editing non si evidenzia nulla: il div è di CKEditor.


## Asset del tema - public/assets/

La cartella [public/assets/](https://github.com/TurboLabIt/TurboLab.it/tree/main/public/assets) contiene alcune risorse del tema Newspark che non possono essere gestite via Webpack. Sono caricate con `<script>` diretti in fondo a `base.html.twig`:

````html
<script src="/assets/js/stellarnav.min.js"></script>
<script src="/assets/js/main.js"></script>
````


### main.js

JS principale (custom) del tema Newspark.


### StellarNav

Menu di navigazione responsive ([GitHub](https://github.com/vinnymoreira/stellarnav)). È composto da:

- JS: `public/assets/js/stellarnav.min.js`: originale da GitHub
- CSS: `assets/styles/newspark/stellarnav.css`: modificato da Newspark

Nel CSS è indicata in uso la versione `2.5.0`; non ci sono altri riferimenti di versione sul sito.

Non è gestibile via Yarn perché il repo upstream è privo di `package.json`:

````shell
yarn add stellarnav@https://github.com/vinnymoreira/stellarnav.git
````

> Error: Manifest not found

Per questo motivo il JS è dunque quello fornito da Newspark e resta versionato manualmente in `public/assets/`.

⚠️ Le classi che danno al menu le sue misure, `.light` (testo a 16 px) e `.desktop` (5 px di padding a destra per le voci con un sottomenu), le aggiunge lo script quando parte, dopo il primo disegno della pagina. Prima le voci erano a 15 px; poi si allargavano, con la `transition` di stellarnav, e una passava alla riga sotto, spostando la pagina: su dev0, CLS 0,03 tra 992 e 1399 px con le metriche di Arial, 0,5-0,7 da 1400 px con un font largo come DejaVu Sans (quello di dev0, comune su Linux). Per questo [assets/styles/app.css](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/styles/app.css) dà quelle misure da subito (`.stellarnav > ul > li > a` e, da 992 px, `.stellarnav:not(.mobile) > ul > li.has-sub > a`): se cambiano nel CSS di stellarnav, vanno cambiate anche lì. [tests/Smoke/LayoutShiftGuardTest.php](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Smoke/LayoutShiftGuardTest.php) confronta le due.

Da 992 px in su ogni voce del menu è alta 40 px con qualsiasi font: 10 px di padding sopra e sotto e una `line-height` di 20 px, sempre in [assets/styles/app.css](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/styles/app.css) (`.stellarnav:not(.mobile) > ul > li > a`). Con i 20 px di padding di stellarnav e l'altezza di riga del font erano 59-61 px, con molto spazio vuoto sopra e sotto il testo: ridotte su richiesta di Zane (dicembre 2026). Il menu mobile resta com'è. L'altezza fissa serve anche alla barra, che riserva lo spazio del menu prima che lo script lo costruisca (`.header-menubar`: 54 px sotto i 992 px, il pulsante del menu mobile; una riga, 40 px, da 992; due, 80 px, tra 992 e 1399, dove il menu va a capo con i font di sistema comuni): se cambiano il padding o la `line-height` delle voci, cambiano anche quei valori, e `LayoutShiftGuardTest` controlla che corrispondano.

Sotto i 992 px lo script trasforma il menu nel pulsante del menu mobile (`breakpoint: 991` in [public/assets/js/main.js](https://github.com/TurboLabIt/TurboLab.it/blob/main/public/assets/js/main.js)), ma `stellarnav.css` lo nasconde in attesa dello script solo fino a 768 px: sui tablet in verticale (769-991 px) il menu compariva intero, su più righe, e poi si chiudeva nel pulsante, spostando la pagina (CLS 0,05 su dev0, con tutti i font provati). Per questo [assets/styles/app.css](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/styles/app.css) lo nasconde fino a 991 px finché lo script non ha deciso (`.stellarnav:not(.mobile):not(.desktop) > ul`): dopo, decide il CSS di stellarnav. Se lo script non parte, sotto i 992 px il menu non si vede, come già succedeva sui telefoni.


## Barra "Condividi sui social" e icone social generate

La barra di condivisione degli articoli è 100% first-party: nessun servizio esterno (ShareThis è stato rimosso), quindi visibile anche con gli ad-blocker attivi. È composta da:

- template: [templates/parts/social-share.html.twig](https://github.com/TurboLabIt/TurboLab.it/blob/main/templates/parts/social-share.html.twig)
- JS: [assets/js/social-share.js](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/js/social-share.js) — gestisce l'espansione dei pulsanti, con logiche adeguate per prevenire il CLS
- CSS: [assets/styles/social-share.css](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/styles/social-share.css)

Le icone (disco nel colore del brand + glifo bianco) non sono file committati, ma sono generati da [assets/build-social-icons.mjs](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/build-social-icons.mjs) e scritti in `assets/images/social-icons/` (gitignored), da cui Encore le copia in `public/build/` con hash. `yarn build:icons` è agganciato automaticamente a `dev`, `watch` e `build`. Le stesse icone servono anche la sezione "Seguici" ([FrontendHelper](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/FrontendHelper.php)) e il player YouTube della home.

I glifi provengono da tre pacchetti Yarn, perché nessuno da solo copre tutto:

- **simple-icons**: fonte principale (glifi e colori ufficiali dei brand), ma non include più i marchi Microsoft, LinkedIn e Slack (rimossi per questioni di tutela dei marchi) e non ha un'icona email generica
- **Font Awesome**: glifi "positivi" dove il logo simple-icons è a spazio negativo (facebook e reddit renderebbero invertiti su disco colorato), più linkedin, slack, rss e la busta email
- **bootstrap-icons**: solo `microsoft-teams`

Per aggiungere un canale di condivisione, è necessario agire in due punti:

1. una riga nella tabella `ICONS` del generatore
2. una riga in `ShareChannels` del template (il colore va allineato a mano in entrambi i punti).


## Da Webpack Encore ad AssetMapper: valutato, non fatto

Il passaggio è stato valutato ad agosto 2026 (fattibile, 3 o 4 giorni) e non è iniziato: serve prima una decisione. Le condizioni poste: niente di scaricato o generato va mai committato (si scarica al deploy, e se fallisce restano gli asset precedenti), i Core Web Vitals non peggiorano, misurati, e Node e Yarn possono anche sparire (le icone le genererebbe un comando PHP).

Cosa ne decide il costo:

- come arriva il CSS: `app.css` è un file a parte, `inline_css()` serve solo il foglio della pagina
- CKEditor dal suo build ESM per browser: più pesante, ma lo carica solo chi scrive
- i vecchi plugin jQuery (slick, is-in-viewport, odometer), che vorrebbero un modulo `jquery` locale
- `public/assets/`, la cartella del tema, che è anche quella in cui scrive AssetMapper: andrebbe spostata
- `ForumIntegrationBuilder`, che copia nei template di phpBB i tag già generati
- circa 25 `import` relativi senza `.js`

⚠️ Al deploy del passaggio `public/build` va tenuta: le pagine in cache chiedono i vecchi indirizzi ancora per un po' (10 minuti, 4 ore per articoli, tag e autori).


## Altre immagini (loghi, icone, forum, contenuti, ...)

🔗 Vedi: [Gestione delle immagini](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/images.md)
