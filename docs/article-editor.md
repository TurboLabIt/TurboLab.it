# [Editor degli articoli e calendario](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/article-editor.md)

Questo documento tratta l'interfaccia di chi scrive: l'editor nella pagina dell'articolo (salvataggio, video di YouTube, terminali, data di pubblicazione, menu, `Verifica`) e il calendario.


## Editor: un articolo modificato altrove si ricarica da solo, e non si sovrascrive per sbaglio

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


## Video di YouTube: li gestisce MediaEmbed di CKEditor, si salvano come li vuole il server

La finestra che chiede l'URL, l'anteprima del filmato e la trasformazione in video di un URL incollato sono di [MediaEmbed](https://ckeditor.com/docs/ckeditor5/latest/features/media-embed/media-embed.html), una funzione di CKEditor. Di nostro, in [youtube.js](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/js/ckeditor-plugins/youtube.js), ci sono gli indirizzi riconosciuti (un singolo video di YouTube: niente playlist, niente altri siti), i testi in italiano, l'icona e due conversioni:

- **al caricamento** l'`<iframe>` che arriva con la pagina diventa un video di CKEditor: MediaEmbed, da solo, riconosce soltanto il markup che produce lui
- **al salvataggio** ogni video torna un `<iframe>`, in un `<p>` tutto suo, che il server trasforma in [segnaposto](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/encoding.md#i-link-interni-si-salvano-come-segnaposto). 🛑 Non il `<figure class="media">` di MediaEmbed: il server non ammette quel tag, e tolto quello due video di fila finirebbero nello stesso paragrafo. Un segnaposto torna un video solo se è da solo nel suo elemento, quindi i lettori vedrebbero `==###youtube::code::…###==` come testo

Per chi scrive:

- il filmato si vede ma non parte: CKEditor blocca i clic sul player, perché servono a selezionarlo (per spostarlo, cancellarlo o cambiarne l'URL con il pulsante)
- un URL incollato a metà di una frase la spezza in due, con il video in mezzo; Ctrl+Z rimette l'URL come testo. Incollato su un testo selezionato, lo fa diventare un link

🛑 Niente `GeneralHtmlSupport`, il plugin di CKEditor per l'HTML che non conosce: metteva su ogni video l'etichetta `Oggetto HTML` e lo chiudeva in un `sandbox` vuoto, dove il player di YouTube mostra solo `An error occurred`.

⚠️ CKEditor dà ai video una larghezza minima di `15em`, che con il testo a 20 px sono 300 px: su un telefono uscivano dalla colonna. La toglie [assets/styles/article-edit-ckeditor.css](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/styles/article-edit-ckeditor.css).

Anti-regressione, per quello che il server riceve e salva: [YouTubeVideoStorageTest](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Editor/YouTubeVideoStorageTest.php).


## Pulsante `Terminale`: i comandi con la risposta del PC, come testo

Un terminale è un blocco di codice con il linguaggio `shell` (`HtmlProcessorForStorage::TERMINAL_LANGUAGE`) e un `<kbd>` attorno a quello che si digita:

```html
<pre><code class="language-shell">zane@ubuntu:~$ <kbd>nginx -v</kbd>
nginx version: nginx/1.28.3 (Ubuntu)</code></pre>
```

- **Il prompt propone, l'autore decide, si salva la decisione.** Quando si incolla una sessione, [terminal-session.js](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/js/ckeditor-plugins/terminal-session.js) riconosce i prompt (Linux, Kali su due righe, PowerShell, Prompt dei comandi, `mysql>`) e segna i comandi; `Riga digitata` (Ctrl+Invio) segna le altre righe, o la parte selezionata di una riga, o le libera. 🛑 Segnare una riga non ne cambia mai il testo. Dopo, nessuno rilegge il prompt per capire che cosa è un comando: il solo `#` di root è anche l'inizio di un commento, e i commenti di un file passerebbero per comandi. Per questo, di una sessione con il solo `#`, viene proposta soltanto la prima riga
- **Una sessione incollata su una riga vuota diventa un terminale da sola**, se il suo primo prompt non può essere altro (`utente@pc:~$`, `PS C:\>`): Ctrl+Z la toglie, senza rimetterla come testo. I comandi scritti in `ISTR`, uno per paragrafo o uno per voce di elenco, si convertono selezionandoli tutti e premendo il pulsante. Un elenco fatto solo di quei comandi sparisce, altrimenti la finestra resterebbe appesa al suo primo pallino; dentro a un passo di una guida, invece, il terminale resta nel passo, e la numerazione continua
- **Chi legge riceve una finestra**, costruita dal server ([TerminalRenderer](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/TerminalRenderer.php), da `Article::getBodyForReading()`): un riquadro per ogni comando, con il pulsante per copiarlo. Una risposta (`Continue? [Y/n] Y`, oppure ciò che si digita dopo il solo `>>` con cui uno script fa le domande) non è un comando: resta nell'output, in evidenza e senza pulsante. Del prompt restano il simbolo e la cartella. La costruisce il server e non uno script, così niente si sposta mentre la pagina si carica. L'editor e il feed RSS ricevono il `<pre>`: l'editor prenderebbe la finestra per testo, il feed non ha gli stili
- **Le righe lunghe dell'output scorrono in orizzontale, i comandi vanno a capo**: su un telefono ci stanno 35 caratteri, e a capo si sfascerebbero le tabelle, le colonne di `ls -l` e le finestre dei programmi a tutto schermo, come l'installazione di Ubuntu Server. Una sfumatura sul bordo destro avvisa che la riga continua, perché un telefono non mostra la barra di scorrimento. Il comando, invece, si deve poter leggere per intero prima di impartirlo: va a capo fra una parola e l'altra, mai dopo un trattino, perché `-` a fine riga e `NoRestart` su quella dopo si digiterebbero con uno spazio in mezzo. Per questo il server racchiude le parole in uno `<span>`; il pulsante copia il solo testo. Su un telefono il comando prosegue sotto al prompt: accanto a `PS C:\>` resterebbero due terzi della larghezza. Nell'editor va a capo tutto
- **Da un terminale, e da un blocco `Codice`, si esce come da un'immagine**: la cornice gialla al passaggio del mouse, con i due pulsanti tondi che portano al paragrafo sopra o sotto. Se lì c'è già un paragrafo vuoto, il cursore va in quello. Finché si scrive nel blocco i pulsanti restano visibili, perché su un telefono il mouse non c'è. Tre volte Invio funziona ancora. CKEditor li disegna solo sui suoi *widget*, e un blocco di codice non lo è: qui li aggiunge [code-block-exit.js](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/js/ckeditor-plugins/code-block-exit.js), con le stesse classi, e non si salvano
- **In un terminale la barra del testo selezionato (`ISTR`, grassetto, link) non compare**: lì non serve a nulla, e prenderebbe il posto di quella con `Riga digitata` e `Sistema`
- Nell'editor la fascia dietro i comandi e il colore del prompt sono *marker* di CKEditor, che non si salvano; la finestra è solo CSS
- Il linguaggio `shell` sta in `ALLOWED_CODE_LANGUAGES`, ma il pulsante `Codice` non lo offre e highlight.js non lo conosce

Anti-regressione: [TerminalTest](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Editor/TerminalTest.php).


## Data di pubblicazione: per gli amministratori si apre in un selettore a 24 ore

Agli amministratori, nella *strip* sotto il titolo di un articolo pubblicato, la data è un pulsante ([templates/article/editor/published-at-picker.html.twig](https://github.com/TurboLabIt/TurboLab.it/blob/main/templates/article/editor/published-at-picker.html.twig)): lo stesso testo che vedono tutti, `#17222B` come i link della strip e con una matita, che al clic lascia il posto al selettore (giorno, ora, minuti, "Adesso", "Salva" e ✕; "Adesso" mette l'ora corrente di Roma, qualunque sia il fuso del browser, lasciando il giorno com'è e senza salvarla), gestito da [assets/js/article-edit-publishable.js](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/js/article-edit-publishable.js), con gli stili in [assets/styles/article-edit.css](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/styles/article-edit.css).

- Non è un `<input type="datetime-local">`: quello mostra l'ora come la lingua del browser (AM/PM in un browser inglese), e la sua lista delle ore parte dalle 00. Ora e minuti sono due `<select>`, sempre a 24 ore, con le ore dalle 08 alle 23 e poi dalle 00 alle 07. Il giorno resta un `<input type="date">`, col calendario del browser, che però lo scrive nel formato della sua lingua (in un browser inglese, prima il mese). Lo script ricompone giorno, ora e minuti nel formato che l'endpoint legge.
- ⚠️ Il `display: inline-flex` del form sta in article-edit.css, non nella classe `d-inline-flex`: le utility di Bootstrap sono `!important` come `[hidden] { display: none !important }` del suo reboot, e venendo dopo vincono, quindi il form chiuso resterebbe visibile.


## Calendario: gli amministratori spostano gli articoli trascinandoli

In [/calendario](https://turbolab.it/calendario) un amministratore trascina un articolo su un altro giorno (su un telefono, tenendolo premuto per un secondo) e ne cambia così la data di pubblicazione: [assets/calendar.js](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/calendar.js) la salva con lo stesso endpoint del selettore qui sopra. Il giorno cambia, l'ora resta. La conferma compare solo se la data di partenza o quella di arrivo, ora compresa, è già passata a Roma, qualunque sia il fuso del browser: riordinare gli articoli che devono ancora uscire non chiede nulla. Una guida in programma a mezzanotte la chiede quindi anche quando la si sposta a oggi. Se il server rifiuta o non risponde, l'articolo torna dov'era, con il motivo.

- Chi può spostare lo dice la pagina, non gli eventi: `/calendario/eventi` salta il login (`AUTH_IGNORED_ROUTES`) ed è uguale per tutti. Solo agli amministratori ([ArticleSentinel::canMoveOnCalendar()](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/Sentinel/ArticleSentinel.php)) la pagina dà `data-set-published-at-url`, e senza quell'indirizzo lo script non rende trascinabile nulla
- Per tutti gli altri il calendario finisce con il giorno dell'ultimo articolo (`data-max-date`), o dell'ultimo video programmato se viene dopo ([vedi youtube.md](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/youtube.md)); per gli amministratori non finisce, altrimenti l'ultimo articolo in programma non si potrebbe spostare più avanti
- Dopo ogni salvataggio, riuscito o no, il calendario ricarica gli eventi: quello che si vede è quello che c'è nel database
- Il titolo di un evento occupa al massimo due righe, poi finisce con "…" (`-webkit-line-clamp`); quello intero compare al passaggio del mouse, nel tooltip del browser. Mostrarlo tutto, su quante righe servono, rendeva il mese alto il doppio e confuso. Sotto i 768 px resta su una riga sola: un giorno è largo una cinquantina di pixel, e due righe basterebbero appena per l'icona e l'ora
- Il calendario è alto quanto i suoi eventi, e almeno 700 px (`height: 'auto'`, più il `min-height` di `calendar.css`, che gli tiene il posto prima che lo script lo disegni): di suo FullCalendar mantiene le proporzioni, e un mese pieno scorrerebbe dentro il riquadro
- Ogni evento ha un'icona al posto del pallino di FullCalendar, la stessa che il sito usa altrove: il giornale verde per le news, il libro blu per gli articoli, il logo di YouTube o di YouTube Shorts per i video. Il server dà la classe (`className`), [assets/styles/calendar.css](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/styles/calendar.css) l'icona


## Menu dell'editor con scelte lunghe: vanno a capo sui telefoni e si aprono dove c'è posto

Le scelte dei menu "Uso AI" e "Stato di pubblicazione" ([ai-badge.js](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/js/ckeditor-plugins/ai-badge.js), [publishing-status.js](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/js/ckeditor-plugins/publishing-status.js)) arrivano a una sessantina di caratteri. CKEditor limita il pannello di un menu al 75% della finestra (`max-width: 75vw`) e il suo reset (`.ck-reset_all`) mette `white-space: nowrap` a tutta la sua interfaccia: su un telefono da 390 px le scelte uscivano dal pannello e dallo schermo, e la pagina si allargava (426 px con "Uso AI", 578 con il menu di stato di un amministratore, 502 con quello di un autore). Entrambi i menu passano da `fitLongChoices()` ([assets/js/article-edit-dropdown.js](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/js/article-edit-dropdown.js)), che dà loro la classe `.tli-dropdown-long-labels`, con le sue regole in [assets/styles/article-edit-ckeditor.css](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/styles/article-edit-ckeditor.css):

- il pannello è largo quanto il testo (`width: max-content`), sempre entro il 75%: senza, un pannello in posizione assoluta si misura sul pulsante che lo apre, e su un telefono restava di 197 px;
- le etichette vanno a capo, e solo dove non c'è posto: su tablet e desktop restano su una riga;
- i pulsanti tornano `flex` (la regola comune a tutti i menu li fa `block`, e nel menu "Uso AI" la seconda riga finirebbe sotto la spunta), e la casella della spunta non si restringe: vuota, si azzerava, e le due scelte non erano più allineate.

⚠️ Andare a capo non basta: il pannello deve anche aprirsi dal lato del pulsante dove ci sta. CKEditor sceglie il lato misurando la finestra (`window.innerWidth`), ma su un telefono la finestra si allarga con qualunque cosa esca dallo schermo, compreso il pannello che sta posizionando, misurato dove si era aperto l'ultima volta (all'inizio, verso destra): il lato che sbordava sembrava starci, e a 360, 375 e 412 px "Uso AI" si apriva oltre il bordo e allargava la pagina. Per questo `fitLongChoices()` dà a CKEditor un limite (`panelPositionLimiter`): lo schermo come lo vede la pagina, cioè `clientWidth` e `clientHeight` di `<html>`, che nessun pannello allarga. Non l'elemento `<html>` in sé: Newspark gli dà `height: 100%`, quindi è alto uno schermo, e con la pagina scorsa più in basso è fuori vista e CKEditor lo ignora.


## Pulsante `Verifica`: segnala all'autore, non blocca mai

Il pulsante con il microscopio cerca nell'articolo **salvato** le sviste da correggere prima di pubblicare ([ArticleAdvisor](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/Cms/ArticleAdvisor.php)) e le elenca in una finestra, ognuna con un pezzo di testo per ritrovarla. Sono consigli: l'articolo si salva e si pubblica comunque. Con modifiche non salvate non parte, e chiede di salvarle prima.

Per ora cerca:

- i riferimenti a `docs.google.com/document/` rimasti dalla bozza
- il formato `UPD` (`<ins>`, il riquadro verde) usato come evidenziatore. Serve a segnalare le novità aggiunte dopo la pubblicazione, quindi in un articolo nuovo non ha niente da segnalare

⚠️ Il secondo controllo riguarda solo gli articoli nuovi (`ArticleAdvisor::isNew()`), e tace se il titolo comincia con `[Upd: …]` o se il riquadro si presenta come un aggiornamento (`Trattazione aggiornata a…`). Su un articolo già uscito non si può decidere dal testo: molti aggiornamenti veri non dicono di esserlo (`La versione gratuita non è più disponibile`). La sola data di pubblicazione mancante non basta a dire che un articolo è nuovo, perché `ArticlePlanner` toglie quella passata a ogni cambio di stato: per questo conta anche la data di creazione.

La stessa verifica parte da sola dopo ogni cambio di stato di pubblicazione, tranne `Bloccato/rimosso`. In quel caso la finestra si apre solo se c'è qualcosa da segnalare, o se la richiesta è fallita: un controllo mai avvenuto non deve sembrare un articolo a posto. Chi preme il pulsante riceve invece sempre una risposta, anche `Tutto a posto!` ([article-edit-advise.js](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/js/article-edit-advise.js)).


## 🔗 Vedi anche

- [Stati di pubblicazione degli articoli e news](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/article-publishing.md) — gli stati, chi può cambiarli, quale data riceve un articolo
- [Encoding dei caratteri](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/encoding.md) — cosa succede al testo quando si salva, e quali tag sopravvivono
- [Gestione delle immagini caricate negli articoli](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/images-articles.md) — le immagini caricate dall'editor
- [Video di YouTube sul sito](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/youtube.md) — i video del calendario, anche quelli programmati
