# [Download: file e URL scaricabili negli articoli](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/downloadable-files.md)

Questo documento tratta i **Download**, ovvero i file e gli URL esterni che gli autori mettono a disposizione dei lettori negli articoli. Il documento è una *specifica*: descrive il comportamento voluto e, in breve, l'implementazione attuale.

Nel codice e nel database un Download si chiama `File` (tabella `file`), anche quando è un URL esterno.


## Obiettivi

1. **Un Download è permanente.** Il suo indirizzo, `/scarica/{id}`, non cambia mai. Quando l'elemento cambia (l'URL esterno si sposta, l'autore carica una versione nuova o migliore del file, ...) e la versione precedente non serve più, l'autore modifica il Download: ogni link del sito (testo degli articoli, elenco dei Download dell'articolo, altri articoli che lo usano, forum, ...) eroga subito il nuovo elemento. La versione precedente non viene conservata
2. **Un elemento ⬌ un Download.** Non devono esistere due Download per lo stesso elemento: prima o poi uno dei due resterebbe indietro, e da qualche articolo i lettori scaricherebbero la versione vecchia


## Cos'è un Download

Ogni Download è composto da:

- **sorgente**, una delle due:
  - **file locale**, caricato su TurboLab.it: materiale originale prodotto dall'autore, o file rari/difficili da trovare altrove
  - **URL esterno**: file aggiornati spesso o facilmente reperibili in rete (sito del produttore, GitHub, app store, magnet BitTorrent, ...)
- **titolo**: univoco in tutto il sito (non possono esserci due Download con lo stesso nome). Per un file locale è anche il nome del file scaricato (titolo + `.formato`). Meglio senza numero di versione: il testo dei link nel corpo degli articoli è scritto all'inserimento e non segue il titolo (è dinamico solo l'URL), quindi dopo una sostituzione "Programma 1.2" resterebbe scritto ovunque. È un suggerimento dell'interfaccia, non un vincolo del backend
- **formato**: per un file locale è l'estensione, dedotta dal contenuto (tipo MIME) e non dal nome. Fanno eccezione i file senza un tipo MIME ufficiale (`.ps1`, `.bat`, `.sh`, `.service`, che risultano testo) e gli archivi CAB con un nome proprio, `.diagcab` (pacchetto di risoluzione dei problemi) e `.msu` (pacchetto di aggiornamento di Windows): Windows li esegue solo con la loro estensione, e scaricati come `.cab` li aprirebbe come archivio ([FileEditor::CAB_FORMATS](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/Cms/FileEditor.php), anti-regressione: [FileUploadFormatTest](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Editor/FileUploadFormatTest.php)). Un file senza estensione nel nome (`LICENSE`, il file `hosts` di Windows) prende quella del contenuto (un'immagine ➡ `png`), se il contenuto non è testo, HTML o un tipo senza estensione propria (uno script): in quel caso è rifiutato prima di salvare qualunque cosa, anche da **Sostituisci**, con un messaggio che suggerisce come rinominarlo (`LICENSE.txt`). Un file locale senza formato non ha un nome su disco (`{id}.{formato}`): fallirebbero il Download, la pagina di ogni articolo che lo usa e la manutenzione dei file, quindi il formato è obbligatorio, anche in **Modifica** ([issue #141](https://github.com/TurboLabIt/TurboLab.it/issues/141)). Per un URL esterno descrive (orientativamente) cosa si scarica (`zip`, `iso`, `google play (app store)`, ...)
- autori, articoli che lo usano, numero di download
- **data dell'ultimo aggiornamento**, mostrata ai lettori nell'elenco dei Download dell'articolo per indicare se stanno scaricando una versione recente. Cambia anche quando si corregge solo il titolo o il formato: è accettato

L'identità del Download è il suo ID, quindi il suo URL: la sorgente si può sostituire, l'ID resta.

**Versione o variante?** Una versione nuova dello stesso elemento *sostituisce* il Download (obiettivo 1). Una variante (ad esempio: 32/64 bit, ISO diretta/BitTorrent, versione di un programma "per Windows" o "per Linux", ...) è un elemento diverso, quindi un altro Download, e il titolo lo dice: "Windows 11 Live CD/USB 64 bit (x64)" e "... via BitTorrent" sono due Download legittimi.


## Comportamento atteso

Principi dell'interfaccia:

- **un solo nome**: "Download", sia per i file sia per gli URL
- **prima si cerca, poi si crea**: la verifica dei doppioni fa parte del flusso, non è un passaggio che l'autore deve ricordarsi
- **si sostituisce, non si duplica**: "Sostituisci" è un comando di primo piano, proposto anche quando il sistema riconosce una nuova versione
- **si mostra l'impatto**: chi modifica un Download vede in quali articoli è usato, perché la modifica vale per tutti
- **il sistema compila, l'autore corregge**: titolo e formato si deducono dalla sorgente


### Aggiungere un Download a un articolo

Un solo flusso, sia dal pulsante nella toolbar dell'editor sia dal riquadro sotto l'elenco dei Download dell'articolo (anche sopra, quando i Download sono almeno due). Accetta un **file** (scelto o trascinato, anche più d'uno), un **URL** (incollato) o del **testo** (da cercare): l'autore non deve scegliere prima tra "file" e "URL", lo capisce il sistema da cosa riceve.

1. il sistema cerca i Download che corrispondono:
   - file ➡ stesso contenuto (hash), poi nome del file e titolo simili
   - URL ➡ stesso URL, con una normalizzazione leggera (`http`/`https`, `www.`, `/` finale, ...). I parametri di tracciamento (`utm_*` e simili) restano nell'URL salvato, ma non contano nel confronto: un URL che differisce da uno esistente solo per questi parametri è lo stesso elemento, e si riusa il Download esistente, con i suoi parametri
   - testo ➡ titolo, nome del file, URL
   - l'indirizzo di un Download di TurboLab.it (`https://turbolab.it/scarica/123`, `/scarica/123` o l'ID), copiato ad esempio da un altro articolo ➡ è quel Download: non diventa mai la sorgente esterna di un Download nuovo, che rimanderebbe a un altro. Comunque sia scritto: con `www.` o con maiuscole nel nome del sito, con la `/` finale o ripetuta, con segmenti `.` e `..`
2. **stesso elemento** ➡ lo dice ("Questo file è già su TurboLab.it come «...»") e propone di usare quello: **Usa come link sul testo** o **Usa come riga » Download: ...**
3. **elemento simile** ➡ chiede se è una **nuova versione** di «...» (➡ **Sostituisci**) o una variante (➡ nuovo Download, con un titolo che lo distingua)
4. **nessuna corrispondenza** ➡ nuovo Download, con titolo e formato già compilati: dal nome del file o dall'URL, il formato anche dal sito (Google Play ➡ `google play (app store)`)

Ogni strada termina con il Download collegato all'articolo e il suo link inserito nel testo: sul testo selezionato, oppure come riga a sé `» Download: Titolo`.


### Aggiornare un Download

**Modifica**, nell'elenco dei Download dell'articolo, permette di:

- cambiare titolo e formato
- sostituire la sorgente: caricare la nuova versione del file, o indicare il nuovo URL, anche passando da file locale a URL esterno e viceversa

ID e URL `/scarica/{id}` non cambiano, quindi ogni link segue; il vecchio file locale viene eliminato, e la data dell'ultimo aggiornamento mostrata ai lettori si aggiorna. Prima di confermare, l'autore vede gli altri articoli che usano il Download. Se la nuova sorgente è già un altro Download (stesso contenuto o stesso URL), il sistema lo segnala: due Download con la stessa sorgente sarebbero un doppione.


### Rimuovere un Download da un articolo

L'interfaccia mostra due possibilità alternative, a seconda della situazione:

- **Scollega** se altri articoli lo usano: la conferma li elenca. Un Download in uso altrove non si elimina, per scelta, perché lascerebbe link morti nel loro testo: per disfarsene va scollegato da ogni articolo, e sull'ultimo il pulsante diventa **Elimina**
- **Elimina** se l'articolo è l'ultimo a usarlo

La conferma avvisa se il testo contiene ancora link al Download, perché vanno tolti anche quelli: dopo **Scollega** lo ricollegherebbe il salvataggio successivo, o la manutenzione entro 3 ore, e dopo **Elimina** resterebbero link morti.

Eliminare un Download spetta ai suoi autori e agli editor (vedi [Permessi](#permessi)): un co-autore dell'articolo che non l'ha caricato vede **Scollega** anche sull'ultimo articolo, e il Download resta su TurboLab.it, non collegato a nessun articolo.


### Download collegati, linkati e orfani

Un Download è *collegato* a un articolo quando compare nel suo elenco dei Download, *linkato* quando il testo dell'articolo contiene un link a esso:

- **linkato ma non collegato** ➡ viene collegato automaticamente
- **collegato ma non linkato** ➡ accettabile: è solo segnalato in [/scarica/da-controllare](https://turbolab.it/scarica/da-controllare), perché l'autore lo citi nel testo. Non vi compaiono due articoli i cui Download sono collegati di proposito senza essere linkati: "Chi siamo" (logo, presentazione, ...) e l'articolo dei test automatici (`Article::ID_QUALITY_TEST`, 1939)
- **non collegato a nessun articolo** ➡ candidato all'eliminazione: per ora è solo elencato in [/scarica/da-controllare](https://turbolab.it/scarica/da-controllare), in seguito sarà eliminato automaticamente, come già avviene per le immagini orfane (il comando non c'è ancora: rimandato, per scelta)

Gli articoli *collegati ma non linkati* li corregge anche Claude Code, con la skill [.claude/skills/tli-unlinked-downloads](https://github.com/TurboLabIt/TurboLab.it/tree/main/.claude/skills/tli-unlinked-downloads): il link va dove il testo cita il Download, come riga `» Download:` dopo il paragrafo oppure sulle parole stesse quando la citazione è un inciso, e il resto del testo non cambia.


### Unire due Download doppi

Per i doppioni già esistenti e per quelli che le verifiche non intercettano: "unisci B in A" sposta su A i link e i collegamenti di B in tutti gli articoli, elimina B e fa rispondere `/scarica/B` con un redirect 301 a `/scarica/A`, così funzionano anche i link a B da fuori (come per i tag sostituiti).

**Rimandato.** Una verifica sul database di produzione (novembre 2026, 488 Download) non ha trovato doppioni: nessun contenuto o URL equivalente, e i titoli simili sono varianti legittime (32/64 bit, ISO/BitTorrent, portable, edizioni diverse). Le verifiche all'inserimento impediscono quelli nuovi: si implementa se ricompaiono.


## Permessi

- gli autori possono caricare nuovi Download nei **propri** articoli, collegare Download pre-esistenti ai **propri** articoli oppure aggiungere ai **propri** articoli link a qualsiasi Download. In questo scenario, guida solamente il permesso di modifica *dell'articolo*, non quello ~~del Download~~
- tutti gli autori possono modificare, sostituire e cancellare i **propri** Download

Gli editor possono modificare gli articoli di tutti e gestire i Download di tutti.


## Implementazione (descrizione breve)

Database:

- `file`: `title` (UNIQUE), `format`, `url` (vuoto = file locale), `hash` (UNIQUE: md5 del contenuto per i file locali, dell'URL per quelli esterni), `views`, `updated_at` (la data dell'ultimo aggiornamento mostrata ai lettori)
- `file_author`: chi ha creato il Download
- `article_file`: gli articoli che usano il Download (+ `user_id`: chi l'ha collegato; System, `User::ID_SYSTEM`, quando lo collega la manutenzione perché il testo lo linka: non il primo autore del Download, che può non c'entrare con l'articolo o mancare del tutto, come in alcuni Download esterni)

Backend:

- `/scarica/{id}` ([FileController](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Controller/FileController.php)): un file locale è servito via X-Sendfile da `var/uploaded-assets/files/{id}.{formato}` e scaricato come `titolo.formato`; un URL esterno risponde con un redirect 302. Il Download eredita la visibilità dagli articoli che lo usano; lo modificano i suoi autori e gli editor ([FileSentinel](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/Sentinel/FileSentinel.php))
- `/scarica/{id}` risponde `X-Robots-Tag: noindex` ([NoindexListener](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/EventListener/NoindexListener.php), che fa lo stesso sotto `/ajax/` e `/editor/`), col file come col redirect: ai Download si arriva dagli articoli, non dai risultati di Google. Per questo [robots.txt](https://github.com/TurboLabIt/TurboLab.it/blob/main/public/misc/robots.txt) non blocca `/scarica/`, e non deve tornare a farlo: un `Disallow` nasconde a Google il `noindex` ([perché](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/forum-integration.md#pagine-di-servizio-fuori-dai-risultati-di-ricerca)), e finché c'era decine di Download finivano lo stesso fra i risultati, senza descrizione. ⚠️ Con X-Sendfile nginx tiene solo pochi header dell'app (`Content-Type`, `Content-Disposition`, `Cache-Control`…): la location interna di [nginx.conf](https://github.com/TurboLabIt/TurboLab.it/blob/main/config/custom/nginx.conf) rimanda l'`X-Robots-Tag` che l'app ha messo, quindi le immagini, servite allo stesso modo, restano senza
- il browser può conservare il file scaricato, ma deve chiedere ogni volta se è cambiato (`Cache-Control: no-cache`, dalla location `/xsend-uploaded-assets/files/` di [nginx.conf](https://github.com/TurboLabIt/TurboLab.it/blob/main/config/custom/nginx.conf)): se è lo stesso riceve un 304, senza riscaricarlo, e dopo una sostituzione riceve subito la versione nuova. ⚠️ Le immagini, servite allo stesso modo, restano in cache per un anno: con la stessa scadenza, un Download sostituito continuerebbe a dare la versione vecchia a chi l'ha già scaricato, senza nemmeno una richiesta al sito
- ⚠️ Google Search Console segnala `Errore di reindirizzamento` (`Redirect error`) per i Download che puntano a un link `magnet:` o `ed2k:` (57 a dicembre 2026). È previsto, non c'è niente da correggere: Googlebot segue il redirect nella stessa visita in cui riceve il `noindex`, e un indirizzo che non è `http(s)` non lo può aprire. Una pagina con quell'errore non viene indicizzata, quindi il Download resta comunque fuori dai risultati. 🛑 Niente risposte diverse per i crawler
- il nome del file scaricato, accenti compresi, va nell'header `Content-Disposition` come chiede la RFC 6266 (`HeaderUtils::makeDisposition()` di Symfony): in `filename*`, UTF-8, e in ASCII in `filename` per i client che non leggono l'altro (`Velocità` ➡ `Velocita`, [File::getUserPerceivedFileNameAscii()](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/Cms/File.php)): `attachment; filename=Test_Velocita_dns.ps1; filename*=utf-8''Test_Velocit%C3%A0_dns.ps1`. Un nome già in ASCII va da solo, tra virgolette solo se serve (`filename=setup.exe`). ⚠️ Quando ICU fallisce, `ascii()` di Symfony String restituisce solo la parte già convertita, anche niente (succede con un ideogramma che ICU non conosce seguito da un segno di ripetizione kana, `𱎧ゞ`), e con un nome ASCII vuoto `makeDisposition()` lancia un'eccezione: il download sarebbe un errore 500. Se del titolo non resta nulla, o si perde l'estensione, il nome ASCII è quindi quello su disco, `{id}.{formato}`
- nel testo degli articoli il link è salvato come segnaposto `==###file::id::{id}###==` e mostrato come `/scarica/{id}`: la permanenza dei link (obiettivo 1) c'è già. L'indirizzo è riconosciuto in tutte le grafie dette sopra da [FileUrlGenerator::extractIdFromUrl()](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/Cms/FileUrlGenerator.php), che legge il percorso normalizzato (`UrlGenerator::normalizePath()`): lo stesso controllo vale per la ricerca, per `lookup`, per il rifiuto come sorgente esterna (`FileEditor::enforceNotADownloadAddress()`) e per i link nel testo. Il nome del sito confrontato senza maiuscole e senza `www.` ([UrlGenerator::isInternalUrl()](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/Cms/UrlGenerator.php)) vale per tutti i link interni: scritto così, anche il link a un articolo o a un tag diventa un segnaposto, e un'immagine del sito resta nel testo invece di essere rimossa come esterna
- [FileEditController](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Controller/Editor/FileEditController.php): verifica (`lookup`: stesso contenuto, URL equivalente, titoli simili), upload, creazione da URL, sostituzione della sorgente (`replace`, sia dalla finestra "Aggiungi un Download" sia da **Modifica**), modifica (solo titolo e formato: un nuovo file o URL passa sempre da `replace`, con le sue verifiche), scollega/elimina. Ogni modifica svuota la cache delle pagine degli articoli interessati
- la ricerca della finestra "Aggiungi un Download" ([SearchController](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Controller/SearchController.php)) risponde solo a chi è loggato. Quella per testo usa l'indice FULLTEXT su `title` e `url` (le parole dell'URL contano: "github", "dotnet", ...); punteggiatura e trattini separano le parole, le lettere accentate restano. Il controllo dei Download simili usa l'indice sul solo titolo. ⚠️ Se la ricerca non trova Download appena creati, la causa è probabilmente InnoDB: dopo un `ADD FULLTEXT INDEX` *in-place* (e, pare, dopo un riavvio di MySQL) i suoi ID interni ripartono dal più alto ancora in tabella, e se le righe più recenti erano state eliminate (con i test succede di continuo) le nuove ne riusano gli ID, segnati come cancellati. Rimedio: `OPTIMIZE TABLE file`. Una migration che aggiunge un indice FULLTEXT usa `ALGORITHM=COPY` ([esempio](https://github.com/TurboLabIt/TurboLab.it/blob/main/migrations/Version20261115120000.php))
- un URL esterno può essere un indirizzo web, un magnet BitTorrent o un link ed2k (`File::isValidExternalUrl()`). La normalizzazione per il confronto è `File::normalizeUrlForMatching()`; creando da un URL equivalente a uno esistente, il server riusa il Download esistente
- salvare un articolo collega ogni Download linkato nel testo (solo aggiunte); [uploaded-assets-maintenance.sh](https://github.com/TurboLabIt/TurboLab.it/blob/main/scripts/uploaded-assets-maintenance.sh) fa lo stesso ogni 3 ore con [FilesToArticles](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Command/FilesToArticlesCommand.php) (la rimozione dei collegamenti inutilizzati è disattivata: [#101](https://github.com/TurboLabIt/TurboLab.it/issues/101), i Download collegati e non linkati sono solo elencati), più [FilesHasher](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Command/FilesHasherCommand.php) (ricalcola gli hash e salva quelli cambiati) e [FilesNotFound](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Command/FilesNotFoundCommand.php) (file mancanti su disco o nel database). I risultati sono in [/scarica/da-controllare](https://turbolab.it/scarica/da-controllare): una sezione per ogni controllo che ha trovato qualcosa, mentre quelli senza risultati sono solo elencati in fondo, sotto "Altri controlli effettuati". Con `--dry-run` lo script passa l'opzione a tutti i suoi comandi, e ognuno elenca cosa farebbe senza scrivere niente, né nel database né le liste della pagina
- lo script lancia sempre tutti e cinque i comandi, qualunque cosa sia successa ai precedenti (cron ignora il codice d'uscita, e gli errori restano nel suo log, `var/log/cron_uploaded-assets-maintenance.sh.log`), ed esce con 1 se almeno uno è fallito, dopo una riga che li elenca: `🛑 Failed: FilesNotFound (exit 1)`

Frontend: [link-file.js](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/js/ckeditor-plugins/link-file.js) gestisce la finestra "Aggiungi un Download" e il riquadro omonimo (un file trascinato sul riquadro apre la finestra; fuori dal riquadro viene rifiutato, altrimenti il browser lo aprirebbe al posto dell'articolo non ancora salvato). L'hash di un file è calcolato nel browser, così la verifica non richiede di caricarlo; una ricerca superata da nuovi caratteri digitati viene annullata. [files-edit.js](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/js/files-edit.js) gestisce la modifica (con "Sostituisci con una nuova versione") e Scollega/Elimina. Le funzioni comuni (riconoscere un URL, dedurre titolo e formato, hash) sono in [download-source.js](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/js/download-source.js). ⚠️ L'elenco aggiornato che il server restituisce va messo dentro `#tli-downloadable-files` (`.html()`), mai al suo posto (`replaceWith()`): [article-edit-meta.js](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/js/article-edit-meta.js) tiene il riferimento a quell'elemento, e smetterebbe di aggiornarlo.


## Cosa manca rispetto agli obiettivi

Unicità:

- **ricerca per testo**: su titolo e URL, non sul formato né sugli articoli che usano il Download
- **versione o variante**: i Download simili si trovano solo per titolo (più di metà delle parole in comune con il nome del file o dell'URL)
- **unire due Download**: non c'è (vedi [Unire due Download doppi](#unire-due-download-doppi)); oggi non ci sono doppioni da unire

Interfaccia:

- si aggiunge un Download per volta: di più file trascinati si usa solo il primo
- il formato di un Download esterno si sceglie solo tra quelli già usati


## 🔗 Vedi anche

- [Gestione delle immagini caricate negli articoli](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/images-articles.md) — l'altro contenuto caricato dagli autori: X-Sendfile, immagini orfane, manutenzione periodica
