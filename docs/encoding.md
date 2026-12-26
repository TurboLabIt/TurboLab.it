# [Encoding dei caratteri](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/encoding.md)

L'applicazione deve utilizzare **UTF-8** e **HTML5** ovunque sia possibile.

🛑 Dobbiamo evitare di **salvare a database** i caratteri trasformati nelle rispettive entity (`&egrave;` per `è` oppure `&eacute;` per `é`) se non è STRETTAMENTE indispensabile 🛑

Gli unici caratteri da trasformare in entity, **quando sono parte del contenuto editoriale e devono dunque essere mostrati esattamente così come digitati**, sono quelli con un significato speciale in HTML:

- `&` ➡ `&amp;`
- `<` ➡ `&lt;`
- `>` ➡ `&gt;`

Questo è il set minimo: se non vengono trasformati in entity, il parser non è poi in grado di capire se costituiscano istruzioni di markup oppure testo. Ad esempio:

- `<strong>` oppure `1 < 3 > 2`

`"` (`&quot;`) e `'` (`&apos;`) devono essere trasformate in entity SOLO quando sono contenuto editoriale e dobbiamo stamparli all'interno di un attributo HTML. Questo, generalmente, avviene solo in visualizzazione: a database queste entity non devono figurare.

Rispettando queste specifiche, l'HTML generato supera la [validazione W3C](https://validator.w3.org).


## Quando convertire

La regola da seguire è:

> the database should store the cleanest possible raw data: sanitize on input, escape on output

L'argomentazione è:

> it gives you the most flexibility when choosing how and where to output that data

Alla luce di questo, utilizziamo strategie differenti a seconda che il testo sia:

1. **testo semplice** che non deve contenere tag HTML - ad esempio: titoli e tag
2. **HTML vero e proprio** - ad esempio: abstract o body degli articoli


## Strategia 1: testo semplice (no-HTML)

> decode, store, encode-on-view

Quando l'utente esegue il submit del form da [/scrivi](https://turbolab.it/scrivi), il titolo del nuovo articolo viene POSTato esattamente così come digitato dall'utente (il browser non fa alcuna conversione):

````
Come mostrare un "messaggio" con 'JS' - <script>alert("bòòm");</script>
````

La strategia prevede di:

1. decodificare le entity in caratteri - non strettamente necessario in inserimento (lo è in modifica, v. seguito), ma gestisce comunque la circostanza in cui l'autore scriva volontariamente e letteralmente `per&ograve;`
2. salvare il testo a database as-is, inclusi eventuali tag `<script>`
3. in visualizzazione, per il tag `<title>` oppure `<h1>`: trasformare le entity minime (`&`, `&lt;`, `&gt;`)
4. in visualizzazione, per i tag come `<meta ... content="<title>"`: trasformare le entity minime, più `&quot;` e `&apos;`

---

Allo stesso modo: quando l'utente effettua il submit del titolo modificato, il testo viene POSTato esattamente così com'è (il browser non fa alcuna conversione). In questo caso, però, la trasformazione in entity era già stata svolta dall'applicazione. Riceveremo quindi:

````
Come mostrare un "messaggio" con 'JS': &lt;script&gt;alert("bòòm");&lt;/script&gt;
````

Applicando la stessa strategia di cui sopra, il testo verrà comunque salvato correttamente.


## Strategia 2: HTML vero e proprio

> purify, view-as-is

Qui non possiamo applicare la strategia precedente, perché abbiamo un misto di testo semplice e HTML. Solo il client conosce le semantiche "testo" oppure "tag HTML" di quanto POSTato:

````
<p>Per mostrare un "messaggio" in \'JS\', si usa: <tt>&lt;script&gt;alert(&quot;bòòm&quot;);&lt;/script&gt;</tt></p>
<p><img src="..."></p>
<p>Però, testo anche un XSS: <script>alert("bòòm");</script></p>
````

Ci limitiamo dunque a:

1. utilizzare [HTML Purifier](http://htmlpurifier.org/) per rimuovere i tag malformati o non permessi, compreso `<script>`
2. salvare il testo ottenuto a database
3. in visualizzazione: mostriamo il testo as-is, senza passarlo di nuovo da HTML Purifier. Cambiano solo i [segnaposto](#i-link-interni-si-salvano-come-segnaposto), che tornano indirizzi


### I tag ammessi: pochi, per scelta

Un articolo può contenere solo i tag di [HtmlProcessorForStorage::ALLOWED_TAGS](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/HtmlProcessorForStorage.php): paragrafi, titoli `<h2>`, elenchi, link, immagini, video di YouTube, blocchi di codice, terminali e poche formattazioni. Niente `<h1>` (la pagina ne ha già uno), altri livelli di titolo o tabelle: servirebbero soprattutto a impaginazioni "artistiche", come una tabella 1x2 per fingere due colonne. ⚠️ Un tag fuori dall'elenco sparisce al salvataggio senza alcun messaggio, anche se l'editor lo mostra.

Fanno eccezione i post sponsorizzati, che ammettono anche i titoli da `<h3>` a `<h6>` e le tabelle (`ALLOWED_TAGS_EXTENDED`):

- lo decide la colonna `article.allow_extended_html`, scritta una volta sola: alla creazione dell'articolo, se un membro dello staff ha scelto il formato sponsorizzato ([ArticleNewController](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Controller/Editor/ArticleNewController.php)). Serve una colonna perché quel formato non viene mai salvato (l'articolo diventa una news di System), e dopo non ci sarebbe più modo di riconoscerlo. Non ci sono né un pulsante né un endpoint per cambiarla, per scelta
- 🛑 il salvataggio la legge dall'articolo, mai dalla richiesta
- 🛑 `purify()` tiene un'istanza di HTML Purifier per ognuno dei due elenchi. Con una sola, il primo testo elaborato deciderebbe i tag ammessi anche per tutti quelli dopo, nello stesso processo, senza alcun errore
- con il flag, l'editor carica anche i plugin per tabelle e titoli: senza, CKEditor non li riconosce e li appiattisce al primo salvataggio. Senza il flag, rifiuta di incollare una tabella e lo dice ([table-paste-guard.js](https://github.com/TurboLabIt/TurboLab.it/blob/main/assets/js/ckeditor-plugins/table-paste-guard.js)), invece di lasciarla ridurre dal server a un paragrafo unico

Anti-regressione: [ArticleBodyExtendedHtmlTest](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Security/ArticleBodyExtendedHtmlTest.php), [ArticleNewSponsorFormatTest](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Security/ArticleNewSponsorFormatTest.php).


### I link interni si salvano come segnaposto

Dopo HTML Purifier, `HtmlProcessorForStorage::processArticleBody()` sostituisce gli indirizzi del sito con segnaposto che contengono solo l'ID. [HtmlProcessorForDisplay](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/HtmlProcessorForDisplay.php) li trasforma nell'URL canonico del momento, quindi i link seguono un articolo anche se cambia titolo o tag:

- articolo, con l'URL lungo o con quello breve (`/1939`) ➡ `==###contenuto::id::{id}###==`; tag ➡ `==###tag::id::{id}###==`; Download ➡ `==###file::id::{id}###==`, che lo collega anche all'articolo
- immagine del sito ➡ `==###immagine::id::{id}###==`. Un'immagine esterna diventa la scritta `*** IMMAGINE ESTERNA RIMOSSA AUTOMATICAMENTE ***`
- video di YouTube ➡ `==###youtube::code::{codice}###==`. Il suo `/embed/` è l'unico iframe ammesso

⚠️ Del link resta solo l'ID: una `?query` o un `#frammento` vanno persi, e se l'elemento non esiste più il link punta a `#`. Nel database ci sono ancora indirizzi veri e propri, salvati prima che venissero riconosciuti: diventano segnaposto al salvataggio successivo dell'articolo, e non c'è niente da correggere.

Anti-regressione: [ArticleLinkStorageTest](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Editor/ArticleLinkStorageTest.php), [FileLinkStorageTest](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Editor/FileLinkStorageTest.php), [ImageAnimatedStorageTest](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Editor/ImageAnimatedStorageTest.php).


### Quello che si porta dietro un testo incollato da Word o Google Docs

Lo stesso `processArticleBody()` ripulisce, in ogni articolo:

- i titoli numerati di Word, che arrivano ognuno dentro un elenco di una sola voce, e ripartono quindi tutti da "1.": resta il titolo, l'elenco sparisce
- grassetto e corsivo dentro i titoli, interi o in parte (`HEADING_NOISE_TAGS`): un titolo è già in evidenza. Il barrato resta di proposito, perché ha un significato, e fuori dai titoli non cambia nulla
- i link attorno alle immagini: resta la sola immagine

Anti-regressione: [HeadingNormalizationTest](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Editor/HeadingNormalizationTest.php).


## Salvataggio

L'ingresso in salvataggio è sempre [TextProcessor](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/TextProcessor.php), con un metodo dedicato a ogni strategia:

- **Strategia 1** (titoli, tag): `processRawInputTitleForStorage()` — decodifica le entity (`HtmlProcessorBase::decode()`) e salva il testo grezzo
- **Strategia 2** (body dell'articolo): `processRawInputBodyForStorage()` — passa l'HTML in `HTMLPurifier`, dentro [HtmlProcessorForStorage](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/HtmlProcessorForStorage.php)

Entrambe le strategie normalizzano la "tipografia fine" ([Dictionary::FINE_TYPOGRAPHY_CHARS](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/Dictionary.php)): tutte le lineette tipografiche (trattini Unicode, barra orizzontale, segno meno) diventano `-`, le virgolette curve e gli pseudo-apostrofi (accento acuto, prime, ecc.) diventano dritti e il non-breaking space diventa uno spazio normale — qualunque sia la grafia in ingresso: carattere UTF-8, entity con nome o riferimento numerico. Il backtick e le virgolette basse « » (richieste per le citazioni) restano intatti. In coda, vengono corretti gli errori d'accento sempre-sbagliati: `E'` a inizio frase → `È`, la parola `po'` ricostruita da qualsiasi refuso (`pò`, `pó`, `po` nudo — mai `Po` maiuscolo né `.po`), accenti sbagliati (`perchè` → `perché`, `nè` → `né`, `quì` → `qui`, …), accenti mancanti su parole inequivocabili (`piu` → `più`, `citta` → `città`, …), la scorciatoia vocale+apostrofo (`PIU'` → `PIÙ`, `pubblicita'` → `pubblicità`, …), l'elisione sbagliata davanti ai maschili (`un'altro` → `un altro`: cade solo l'apostrofo, la parola resta com'è digitata; lista chiusa `TextProcessor::ELISION_MASCULINE_WORDS` di sole parole senza alcuna lettura femminile — `un'utente`, `un'assistente` e gli aggettivi epiceni come `un'utile opzione` restano intatti) e — regole editoriali — ogni variante di `menù` → `menu`, più i nomi propri editoriali `internet` → `Internet`, `pasqua` → `Pasqua`, `ferragosto` → `Ferragosto` e `capodanno` → `Capodanno` quando sono ben delimitati (mai in URL, percorsi o dentro `<code>`; `natale` resta fuori lista: è anche l'aggettivo di "città natale"). Le liste (`TextProcessor::ACCENT_MISSPELLED_WORDS` / `ACCENT_MISSING_WORDS` / `ACCENT_SURROGATE_WORDS`) sono rigorosamente opt-in, mai a regola generale: `lacchè`, `onestà`, `giacche`, il `retro`, il fiume `Po` e i `'DONE'` citati nel codice restano intatti. Anti-regressione: [FineTypographyNormalizationTest](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Editor/FineTypographyNormalizationTest.php).

Le correzioni valgono per ciò che si salva da ora in poi: un articolo già nel database viene corretto al suo prossimo salvataggio, e per scelta non si convertono tutti in blocco (l'unica eccezione sono le frecce, qui sotto). Sono scelte anche le parole lasciate fuori: `e'` minuscolo da solo, `ne'`, `la'`, `si'`, `dò`, `sù`, `UN PO` tutto maiuscolo, un `E'` attaccato al punto della frase precedente. 🛑 Niente minuscolo automatico per mesi e giorni, scartato dopo una prova sui testi degli articoli: "di Maggio" può essere un cognome, "Domenica delle Palme" una ricorrenza, "Martedì" il nome di una cartella.

Per ultime, le frecce digitate da tastiera diventano simboli: `->`, `-->` e `--->` diventano `→`, mentre `<-`, `<--` e `<---` diventano `←`. Se ne occupa [TextProcessor::replaceWithRealSymbols()](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/TextProcessor.php), per entrambe le strategie. Vale solo se la freccia ha uno spazio da entrambi i lati, come nei percorsi dei menu (`Start -> Impostazioni`), anche dentro `<code>`, dove gli autori ne scrivono la maggior parte. Senza uno dei due spazi la freccia resta com'è, perché può essere codice (`$obj->metodo`, `<!-- ENDIF -->`), una freccia doppia (`HDMI <-> DVI`) o la freccia stessa, da sola nel suo `<code>`. I simboli non sono `➡` e `⬅` perché quelli sono anche emoji: chi legge da Windows vedrebbe un pulsante blu, mentre nell'editor, che usa altri font, sembrerebbero a posto. Un comando o una riga di configurazione con gli spazi attorno alla freccia va scritto in un blocco di codice (pulsante `Codice` dell'editor), che non viene mai toccato: è il caso di `alias /var/lib/mysql/ -> /media/sd/mysql-datadir/,` per AppArmor ([articolo #3363](https://turbolab.it/3363)). Gli articoli precedenti sono stati convertiti tutti insieme il 17 dicembre 2026, direttamente nel database e senza toccarne la data di aggiornamento, comprese le frecce senza spazi che erano chiaramente tali (`Strumenti->Opzioni`), lette una per una: quelle rimaste sono codice o frecce doppie.

⚠️ La sostituzione delle frecce deve restare dopo HTMLPurifier, e non può stare in `Dictionary::FINE_TYPOGRAPHY_CHARS`: quella lista vale anche dentro `<pre>` e viene applicata una prima volta all'HTML grezzo, dove sparirebbe anche il `-->` che chiude un commento, e HTMLPurifier scarterebbe tutto il testo che lo segue. Anti-regressione: [RealSymbolsTest](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Editor/RealSymbolsTest.php).

I blocchi di codice `<pre>` (pulsante `Codice` dell'editor, permessi in ogni articolo) sono byte-significativi. La normalizzazione tipografica si applica anche lì, di proposito: virgolette curve e nbsp dentro un comando sono danni da incolla, e un comando deve funzionare quando il lettore lo copia. Tutti gli altri fixer testuali — collasso dei doppi spazi (dentro `<pre>` sono l'indentazione!), correzioni d'accento (`velocita` può essere un identificatore, `E'...'` una stringa PostgreSQL), frecce (`->` è un operatore in molti linguaggi), riparazioni legacy di `fixFormattingErrors()` (un blocco che inizia con `>>` diventerebbe `»`) — saltano i blocchi `<pre>` in blocco, tramite `HtmlProcessorBase::applyOutsidePreBlocks()`. HTMLPurifier invece vede **sempre** l'intero documento, `<pre>` compreso: la sanitizzazione non deve avere buchi. Il `<code>` interno può dichiarare il linguaggio (`class="language-*"`, evidenziato in pagina da highlight.js): i valori sono limitati da `Attr.AllowedClasses` a `HtmlProcessorForStorage::ALLOWED_CODE_LANGUAGES` — la stessa lista da cui il template costruisce il menu dell'editor (globale Twig `CodeLanguages` → `data-code-languages`), così l'editor non può offrire ciò che il purifier poi rimuoverebbe. Il default è nessuna classe = nessuna evidenziazione, e `class` resta un attributo del solo `<code>`. Un blocco con il linguaggio `shell` è [un terminale](https://github.com/TurboLabIt/TurboLab.it/blob/main/docs/article-editor.md#pulsante-terminale-i-comandi-con-la-risposta-del-pc-come-testo), l'unico posto in cui si conserva il tag `<kbd>`: altrove il salvataggio toglie il tag e lascia il testo. Anti-regressione: [CodeBlockStorageTest](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Editor/CodeBlockStorageTest.php).


## Visualizzazione

I metodi PHP devono sempre ritornare il testo così-come-salvato. La gestione del rendering corretto è demandata a Twig:

- **Strategia 1** (titoli, tag): nulla da fare se non invocare il campo (es.: `{{ Article.title }}`)
- **Strategia 2** (HTML *sanitizzato*/fidato): usare `|raw` per mostrare l'HTML — es. `{{ Article.bodyForDisplay|raw }}`. `|raw` va usato **solo** su HTML sanitizzato/fidato — corpo dell'articolo (`bodyForDisplay`), corpo/abstract dei *badge* (set fisso *admin-seeded*), regole forum (`mainText`, corpo sanitizzato di un articolo), `content:encoded` (CDATA) del feed RSS — e **mai** su testo utente grezzo
- **Caso ibrido — abstract**: è memorizzato come HTML (Strategia 2) ma **mostrato come testo semplice** (meta description, liste). [Article::getAbstract()](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/Cms/Article.php) fa `strip_tags` + `decode`, quindi si invoca **senza** `|raw` (`{{ Article.abstract }}`, auto-escape come la Strategia 1)

⚠️ **Testo fuori dai tag.** I body importati da TLI1 hanno molto testo fuori da ogni elemento (`<p></p>⏎Cercando in giro per il Web:⏎<ul>…`), e `bodyForDisplay` lo fa passare, come tutto il body, da `HtmlProcessorBase::parseHTML()`. Dalla 2.14 libxml ha un parser HTML5 riscritto che, con `LIBXML_HTML_NOIMPLIED`, scarta in silenzio ogni nodo di testo senza un elemento padre: il vecchio parser HTML4 lo metteva in un `<p>` implicito. Da giugno 2026 (PHP 8.5.7 / libxml 2.15.2) le pagine non lo mostravano più, e nemmeno l'editor, che si carica dallo stesso `bodyForDisplay`: il salvataggio successivo, anche solo del titolo, lo cancellava per sempre. Ora `parseHTML()` analizza il body dentro un `<body>` esplicito, mette in un `<p>` ogni sequenza di contenuto inline che contiene testo (`implyParagraphs()`, come faceva libxml) e poi riporta tutto al primo livello, dove lo aspettano i chiamanti. Il salvataggio non cambia: lì `AutoFormat.AutoParagraph` di HTMLPurifier avvolge già il testo prima del parse. 🛑 Mai un `loadHTML()` diretto su un body: sempre `parseHTML()`, che toglie anche il prefisso `<?xml encoding="utf-8" ?>` dopo averlo usato (il nuovo parser lo legge come un commento, e resterebbe nel testo). Quel prefisso va tenuto: le alternative (`mb_encode_numericentity()`, `<meta charset>`) rovinano le emoji. Anti-regressione: [ArticleBodyLooseTextTest](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Editor/ArticleBodyLooseTextTest.php).

---

Eccezione: phpBB salva a database i titoli e nomi già encodati:

````
Commenti a &quot;Ricevere &quot;TurboLab.it&quot; via email: Come dis/iscriversi dalla newsletter&quot;

TLITester&lt;img src=x onerror=alert(document.domain)&gt;
````

L'esempio sopra è, rispettivamente, il titolo di un *topic* (i commenti a un articolo) e uno username. I relativi metodi PHP ([Topic->getTitle()](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/PhpBB/Topic.php) e [Post->getTitle()](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/PhpBB/Post.php), [User->getUsername()](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/User.php)) devono quindi decodificarli esplicitamente prima di ritornare.

I titoli dei video YouTube, invece, arrivano grezzi da `playlistItems` (`NON SI CHIAMA "CHIAVETTA USB"!`), e [YouTubeChannelApi](https://github.com/TurboLabIt/TurboLab.it/blob/main/src/Service/YouTubeChannelApi.php) li ritorna così come sono: decodificarli trasformerebbe in caratteri le entità che un titolo contiene davvero come testo (`&nbsp;`). ⚠️ L'API `search` li restituisce già encodati (`&quot;`). Ogni consumatore li encoda una volta sola: Twig nella homepage e nella newsletter, `htmlspecialchars` nel post Telegram. Anti-regressione: [YouTubeTitleEncodingTest](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Editor/YouTubeTitleEncodingTest.php).


## Articolo e test

🔗 Esempio live su TLI: [Come svolgere test automatici su TurboLab.it](https://turbolab.it/1939)

I test su questo articolo vengono eseguiti in:

- [ArticleEditorTest](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Editor/ArticleEditorTest.php)
- [ArticleTest](https://github.com/TurboLabIt/TurboLab.it/blob/main/tests/Smoke/ArticleTest.php)


## Riferimenti

- stackoverflow: [Store html entities in database?](https://stackoverflow.com/q/1970880/1204976)
- softwareengineering: [Should I HTML encode all output from my API?](https://softwareengineering.stackexchange.com/q/117512/165409)
- forum TLI: [phpBB come salva l'HTML a database?](https://turbolab.it/forum/viewtopic.php?t=13553)
